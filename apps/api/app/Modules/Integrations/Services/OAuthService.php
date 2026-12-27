<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Services;

use App\Core\Exceptions\ApiException;
use App\Modules\Identity\Models\AccessToken;
use App\Modules\Identity\Models\User;
use App\Modules\Integrations\Models\OauthAuthorizationCode;
use App\Modules\Integrations\Models\OauthClient;
use App\Modules\Integrations\Models\OauthRefreshToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * OAuth 2.0 authorization-code flow with mandatory PKCE (S256) and rotating refresh tokens. Access tokens are ordinary
 * organisation-scoped API tokens of kind "oauth", so every Portal API rule (scopes, member role, rate limit) applies unchanged.
 * Codes and refresh tokens are stored only as SHA-256 hashes. Reusing a refresh token revokes the whole chain.
 */
final class OAuthService
{
    /** Permissions an app can never be granted, same as an API key. */
    public const FORBIDDEN = ['members.manage', 'ownership.transfer', 'org.delete', 'api_tokens.manage'];

    /**
     * @param  list<string>  $redirectUris
     * @param  list<string>  $scopes
     * @return array{client: OauthClient, secret: ?string}
     */
    public function createClient(string $organizationId, string $userId, string $name, ?string $description, array $redirectUris, array $scopes, bool $confidential): array
    {
        foreach ($redirectUris as $u) {
            self::assertRedirect($u);
        }
        $secret = $confidential ? 'ncs_'.Str::random(40) : null;
        $client = OauthClient::query()->create([
            'organization_id' => $organizationId, 'name' => $name, 'description' => $description, 'client_id' => 'ncc_'.Str::lower(Str::random(28)),
            'secret_hash' => $secret ? hash('sha256', $secret) : null, 'redirect_uris' => array_values(array_unique($redirectUris)), 'scopes' => array_values(array_unique($scopes)), 'created_by' => $userId,
        ]);

        return ['client' => $client, 'secret' => $secret];
    }

    public static function assertRedirect(string $uri): void
    {
        $p = parse_url($uri);
        $host = strtolower((string) ($p['host'] ?? ''));
        $loopback = in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
        if (($p['scheme'] ?? '') !== 'https' && ! (($p['scheme'] ?? '') === 'http' && $loopback) || $host === '' || isset($p['fragment']) || isset($p['user'])) {
            throw ApiException::make('oauth.redirect_invalid', "“{$uri}” is not an allowed redirect URI (https, or http on localhost; no fragment).", 422);
        }
    }

    /** @param list<string> $requested */
    public function authorize(OauthClient $client, User $user, string $orgId, array $requested, string $redirectUri, string $challenge, string $method, ?string $state, array $userPermissions): string
    {
        if ($client->revoked_at !== null || $client->organization_id !== $orgId) {
            throw ApiException::make('oauth.client_invalid', 'This application is not available for this organisation.', 403);
        }
        if (! in_array($redirectUri, $client->redirect_uris, true)) {
            throw ApiException::make('oauth.redirect_mismatch', 'The redirect URI is not registered for this application.', 422);
        }
        if ($method !== 'S256' || ! preg_match('/^[A-Za-z0-9\-._~]{43,128}$/', $challenge)) {
            throw ApiException::make('oauth.pkce_required', 'PKCE with code_challenge_method=S256 is required.', 422);
        }
        $scopes = array_values(array_unique($requested));
        $over = array_diff($scopes, $client->scopes);
        $notHeld = array_diff($scopes, array_diff($userPermissions, self::FORBIDDEN));
        if ($over !== [] || $notHeld !== [] || $scopes === []) {
            throw ApiException::make('oauth.scope_invalid', 'Requested scopes are not allowed for this application or for your role: '.implode(', ', array_merge($over, $notHeld)).'.', 422);
        }
        $code = Str::random(48);
        OauthAuthorizationCode::query()->create(['code_hash' => hash('sha256', $code), 'client_id' => $client->id, 'user_id' => $user->id, 'organization_id' => $orgId, 'scopes' => $scopes,
            'redirect_uri' => $redirectUri, 'code_challenge' => $challenge, 'expires_at' => now()->addSeconds((int) config('nelsis.integrations.oauth.code_ttl_seconds')), 'created_at' => now()]);

        return $redirectUri.(str_contains($redirectUri, '?') ? '&' : '?').http_build_query(array_filter(['code' => $code, 'state' => $state], fn ($v) => $v !== null));
    }

    /** @return array<string, mixed> */
    public function exchangeCode(string $clientId, ?string $clientSecret, string $code, string $redirectUri, string $verifier): array
    {
        $client = $this->client($clientId, $clientSecret);

        $out = DB::transaction(function () use ($client, $code, $redirectUri, $verifier) {
            $row = OauthAuthorizationCode::query()->where('code_hash', hash('sha256', $code))->lockForUpdate()->first();
            if (! $row || $row->client_id !== $client->id) {
                throw ApiException::make('oauth.invalid_grant', 'The authorization code is invalid.', 400);
            }
            if ($row->used_at !== null) {
                // A replayed code is a sign of theft: revoke whatever it produced.
                AccessToken::query()->where('oauth_client_id', $client->id)->where('tokenable_id', $row->user_id)->where('organization_id', $row->organization_id)->where('kind', 'oauth')->delete();
                OauthRefreshToken::query()->where('client_id', $client->id)->where('user_id', $row->user_id)->update(['revoked_at' => now()]);

                return ['__replay' => 'The authorization code was already used.'];   // thrown after commit, or the revocation above would roll back
            }
            if ($row->expires_at->isPast() || $row->redirect_uri !== $redirectUri) {
                throw ApiException::make('oauth.invalid_grant', 'The authorization code has expired or the redirect URI differs.', 400);
            }
            $expected = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
            if (! hash_equals($row->code_challenge, $expected)) {
                throw ApiException::make('oauth.invalid_grant', 'The PKCE code verifier does not match.', 400);
            }
            $row->forceFill(['used_at' => now()])->save();

            return $this->issue($client, (string) $row->user_id, (string) $row->organization_id, $row->scopes);
        });

        return $this->unwrap($out);
    }

    /** @return array<string, mixed> */
    public function refresh(string $clientId, ?string $clientSecret, string $refreshToken): array
    {
        $client = $this->client($clientId, $clientSecret);

        $out = DB::transaction(function () use ($client, $refreshToken) {
            $row = OauthRefreshToken::query()->where('token_hash', hash('sha256', $refreshToken))->lockForUpdate()->first();
            if (! $row || $row->client_id !== $client->id || $row->revoked_at !== null || $row->expires_at->isPast()) {
                throw ApiException::make('oauth.invalid_grant', 'The refresh token is invalid or expired.', 400);
            }
            if ($row->used_at !== null) {
                // Reuse of a rotated token: kill the entire grant.
                OauthRefreshToken::query()->where('client_id', $client->id)->where('user_id', $row->user_id)->where('organization_id', $row->organization_id)->update(['revoked_at' => now()]);
                AccessToken::query()->where('oauth_client_id', $client->id)->where('tokenable_id', $row->user_id)->where('organization_id', $row->organization_id)->where('kind', 'oauth')->delete();

                return ['__replay' => 'The refresh token was already used; the grant has been revoked.'];
            }
            $row->forceFill(['used_at' => now()])->save();
            if ($row->access_token_id) {
                AccessToken::query()->whereKey($row->access_token_id)->delete();
            }

            return $this->issue($client, (string) $row->user_id, (string) $row->organization_id, $row->scopes);
        });

        return $this->unwrap($out);
    }

    /**
     * @param  array<string, mixed>  $out
     * @return array<string, mixed>
     */
    private function unwrap(array $out): array
    {
        if (isset($out['__replay'])) {
            throw ApiException::make('oauth.invalid_grant', (string) $out['__replay'], 400);
        }

        return $out;
    }

    /** RFC 7009: unknown tokens are not an error. */
    public function revoke(string $token): void
    {
        $hash = hash('sha256', $token);
        $r = OauthRefreshToken::query()->where('token_hash', $hash)->first();
        if ($r) {
            $r->forceFill(['revoked_at' => now()])->save();
            if ($r->access_token_id) {
                AccessToken::query()->whereKey($r->access_token_id)->delete();
            }

            return;
        }
        if (preg_match('/^(\d+)\|(.+)$/', $token, $m)) {
            AccessToken::query()->whereKey((int) $m[1])->where('kind', 'oauth')->where('token', hash('sha256', $m[2]))->delete();
        }
    }

    /** Everything an app holds for one organisation, removed at once. */
    public function revokeClient(OauthClient $client): void
    {
        $client->forceFill(['revoked_at' => now()])->save();
        AccessToken::query()->where('oauth_client_id', $client->id)->delete();
        OauthRefreshToken::query()->where('client_id', $client->id)->update(['revoked_at' => now()]);
    }

    private function client(string $clientId, ?string $secret): OauthClient
    {
        $c = OauthClient::query()->where('client_id', $clientId)->first();
        $bad = ApiException::make('oauth.invalid_client', 'Client authentication failed.', 401);
        if (! $c || $c->revoked_at !== null) {
            throw $bad;
        }
        if ($c->secret_hash !== null && ($secret === null || ! hash_equals($c->secret_hash, hash('sha256', $secret)))) {
            throw $bad;
        }

        return $c;
    }

    /**
     * @param  list<string>  $scopes
     * @return array<string, mixed>
     */
    private function issue(OauthClient $client, string $userId, string $orgId, array $scopes): array
    {
        $user = User::query()->findOrFail($userId);
        $ttl = (int) config('nelsis.integrations.oauth.access_ttl_seconds');
        $plain = 'ncl_oat_'.Str::random(48);
        /** @var AccessToken $at */
        $at = $user->tokens()->create(['name' => 'OAuth: '.$client->name, 'token' => hash('sha256', $plain), 'kind' => 'oauth', 'organization_id' => $orgId, 'oauth_client_id' => $client->id,
            'abilities' => array_merge(['customer', 'api', 'oauth'], array_map(fn ($s) => 'scope:'.$s, $scopes)), 'expires_at' => now()->addSeconds($ttl), 'auth_method' => 'oauth']);
        $refresh = 'ncr_'.Str::random(56);
        OauthRefreshToken::query()->create(['token_hash' => hash('sha256', $refresh), 'client_id' => $client->id, 'user_id' => $userId, 'organization_id' => $orgId, 'scopes' => $scopes,
            'access_token_id' => $at->id, 'expires_at' => now()->addDays((int) config('nelsis.integrations.oauth.refresh_ttl_days')), 'created_at' => now()]);

        return ['access_token' => $at->id.'|'.$plain, 'token_type' => 'Bearer', 'expires_in' => $ttl, 'refresh_token' => $refresh, 'scope' => implode(' ', $scopes), 'organization_id' => $orgId];
    }
}

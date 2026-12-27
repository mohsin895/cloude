<?php

declare(strict_types=1);

use App\Modules\Integrations\Http\Middleware\ApiTokenGuard;
use App\Modules\Integrations\Models\ApiRequestLog;
use App\Modules\Management\Services\SettingsRegistry;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;

function dvKey(string $org, array $h, array $extra = []): array
{
    app('auth')->forgetGuards();
    $r = test()->postJson(api("organizations/{$org}/api-tokens"), $extra + ['name' => 'k'.random_int(1, 99999), 'scopes' => ['org.view', 'services.view', 'billing.view', 'services.manage'], 'expires_in_days' => 30], $h)->assertCreated();

    return [$r->json('data.token'), $r->json('data.id')];
}

function dvPkce(): array
{
    $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');

    return [$verifier, rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=')];
}

function dvClient(string $org, array $h, array $over = []): array
{
    app('auth')->forgetGuards();
    $r = test()->postJson(api("organizations/{$org}/developer/oauth/clients"), $over + ['name' => 'Acme CI', 'redirect_uris' => ['https://app.example.com/callback'], 'scopes' => ['org.view', 'services.view'], 'confidential' => true], $h)->assertCreated();

    return [$r->json('data.client_id'), $r->json('data.client_secret'), $r->json('data.id')];
}

/** Runs the whole consent step and returns the authorization code. */
function dvCode(string $org, array $h, string $clientId, string $challenge, array $scopes = ['org.view'], string $redirect = 'https://app.example.com/callback'): string
{
    app('auth')->forgetGuards();
    $to = test()->postJson(api("organizations/{$org}/developer/oauth/authorize"), ['client_id' => $clientId, 'redirect_uri' => $redirect, 'scopes' => $scopes, 'code_challenge' => $challenge, 'code_challenge_method' => 'S256', 'state' => 'xyz'], $h)
        ->assertOk()->json('data.redirect_to');
    parse_str((string) parse_url($to, PHP_URL_QUERY), $q);
    expect($q['state'])->toBe('xyz');

    return $q['code'];
}

beforeEach(function () {
    Notification::fake();
    Cache::flush();
    foreach (['auth', 'cart', 'checkout', 'payments'] as $limiter) {
        RateLimiter::for($limiter, fn () => Limit::none());
    }
    [$owner, $this->orgModel] = $this->owner();
    $this->org = $this->orgModel->id;
    $this->owner = $owner;
    $this->h = $this->bearer($this->signIn($owner));
});

it('issues sandbox keys that work only on the sandbox and live keys that never do', function () {
    [$sbx] = dvKey($this->org, $this->h, ['environment' => 'sandbox']);
    [$live] = dvKey($this->org, $this->h);
    expect($sbx)->toContain('|ncl_sbx_')->and($live)->toContain('|ncl_api_');
    app('auth')->forgetGuards();
    $r = test()->getJson(api("sandbox/organizations/{$this->org}/services"), $this->bearer($sbx))->assertOk();
    expect($r->json('meta.sandbox'))->toBeTrue()->and($r->json('data.0.id'))->toStartWith('sbx_');
    app('auth')->forgetGuards();
    test()->getJson(api("organizations/{$this->org}/services"), $this->bearer($sbx))->assertStatus(403)->assertJsonPath('code', 'api.sandbox_key_on_live');
    app('auth')->forgetGuards();
    test()->getJson(api("sandbox/organizations/{$this->org}/services"), $this->bearer($live))->assertStatus(403)->assertJsonPath('code', 'api.live_key_on_sandbox');
    // Sample data respects the key's scopes and simulates failures on request.
    app('auth')->forgetGuards();
    test()->postJson(api("sandbox/organizations/{$this->org}/orders"), ['product' => 'vps', 'simulate' => 'payment_failed'], $this->bearer($sbx))->assertStatus(402)->assertJsonPath('code', 'sandbox.payment_failed');
    app('auth')->forgetGuards();
    test()->postJson(api("sandbox/organizations/{$this->org}/orders"), ['product' => 'vps'], $this->bearer($sbx))->assertCreated()->assertJsonPath('data.sandbox', true);
    expect(DB::table('orders')->count())->toBe(0);   // nothing real was created
});

it('switches the sandbox off from settings', function () {
    $admin = ordStaff('super-admin');
    test()->putJson(api('staff/mgmt/settings/integrations'), ['values' => ['sandbox_enabled' => false]], $admin['h'])->assertOk();
    Cache::flush();
    app('auth')->forgetGuards();
    test()->postJson(api("organizations/{$this->org}/api-tokens"), ['name' => 's', 'scopes' => ['org.view'], 'expires_in_days' => 30, 'environment' => 'sandbox'], $this->h)->assertStatus(403)->assertJsonPath('code', 'api.sandbox_disabled');
});

it('enforces a per-key rate limit with standard headers and logs the refusal', function () {
    [$key] = dvKey($this->org, $this->h, ['rate_limit_per_minute' => 3]);
    foreach ([1, 2, 3] as $i) {
        app('auth')->forgetGuards();
        $r = test()->getJson(api("organizations/{$this->org}"), $this->bearer($key))->assertOk();
        expect($r->headers->get('X-RateLimit-Limit'))->toBe('3')->and($r->headers->get('X-RateLimit-Remaining'))->toBe((string) (3 - $i));
    }
    app('auth')->forgetGuards();
    $r = test()->getJson(api("organizations/{$this->org}"), $this->bearer($key))->assertStatus(429)->assertJsonPath('code', 'api.rate_limited');
    expect($r->headers->get('Retry-After'))->not->toBeNull()->and($r->headers->get('X-RateLimit-Remaining'))->toBe('0');
    expect(ApiRequestLog::query()->where('status', 429)->count())->toBe(1);
    // Another key of the same organisation is not affected.
    [$other] = dvKey($this->org, $this->h);
    app('auth')->forgetGuards();
    test()->getJson(api("organizations/{$this->org}"), $this->bearer($other))->assertOk();
    // A key cannot be given more than the platform maximum.
    app('auth')->forgetGuards();
    test()->postJson(api("organizations/{$this->org}/api-tokens"), ['name' => 'x', 'scopes' => ['org.view'], 'expires_in_days' => 30, 'rate_limit_per_minute' => 100000], $this->h)->assertStatus(422);
});

it('restricts a key to its IP allow-list (single addresses and CIDR ranges) and rejects malformed rules', function () {
    [$key, $id] = dvKey($this->org, $this->h, ['ip_allowlist' => ['203.0.113.0/24']]);
    app('auth')->forgetGuards();
    test()->getJson(api("organizations/{$this->org}"), $this->bearer($key))->assertStatus(403)->assertJsonPath('code', 'api.ip_not_allowed');   // test client is 127.0.0.1
    app('auth')->forgetGuards();
    test()->patchJson(api("organizations/{$this->org}/api-tokens/{$id}"), ['ip_allowlist' => ['127.0.0.1']], $this->h)->assertOk();
    app('auth')->forgetGuards();
    test()->getJson(api("organizations/{$this->org}"), $this->bearer($key))->assertOk();
    app('auth')->forgetGuards();
    test()->patchJson(api("organizations/{$this->org}/api-tokens/{$id}"), ['ip_allowlist' => ['not-an-ip']], $this->h)->assertStatus(422)->assertJsonPath('code', 'api_token.ip_invalid');
    expect(ApiTokenGuard::ipAllowed('10.1.2.3', ['10.1.0.0/16']))->toBeTrue()->and(ApiTokenGuard::ipAllowed('10.2.2.3', ['10.1.0.0/16']))->toBeFalse()
        ->and(ApiTokenGuard::ipAllowed('2001:db8::5', ['2001:db8::/32']))->toBeTrue()->and(ApiTokenGuard::ipAllowed('1.2.3.4', ['2001:db8::/32']))->toBeFalse();
});

it('records route templates, status and timing for key requests, never bodies, queries or tokens', function () {
    [$key] = dvKey($this->org, $this->h);
    app('auth')->forgetGuards();
    test()->getJson(api("organizations/{$this->org}/services?search=SECRET-QUERY-VALUE"), $this->bearer($key))->assertOk();
    $log = ApiRequestLog::query()->latest('id')->first();
    expect($log->route)->toBe('/organizations/{organization}/services')->and($log->status)->toBe(200)->and($log->method)->toBe('GET');
    $dump = json_encode(DB::table('api_request_logs')->get());
    expect($dump)->not->toContain('SECRET-QUERY-VALUE')->not->toContain(explode('|', $key)[1]);
    // The developer log and usage pages read the same rows, scoped to this organisation.
    app('auth')->forgetGuards();
    $logs = test()->getJson(api("organizations/{$this->org}/developer/logs"), $this->h)->assertOk();
    expect($logs->json('data.0.route'))->toBe('/organizations/{organization}/services');
    app('auth')->forgetGuards();
    $u = test()->getJson(api("organizations/{$this->org}/developer/usage"), $this->h)->assertOk();
    expect($u->json('data.total'))->toBeGreaterThanOrEqual(1)->and($u->json('data.top_routes.0.route'))->toBe('/organizations/{organization}/services');
    // Another organisation sees none of it.
    [$o2, $org2] = test()->owner();
    app('auth')->forgetGuards();
    expect(test()->getJson(api("organizations/{$org2->id}/developer/usage"), test()->bearer(test()->signIn($o2)))->json('data.total'))->toBe(0);
});

it('runs the full OAuth flow: consent, PKCE exchange, API call within scope, rotation and revocation', function () {
    [$clientId, $secret] = dvClient($this->org, $this->h);
    [$verifier, $challenge] = dvPkce();
    $code = dvCode($this->org, $this->h, $clientId, $challenge);
    app('auth')->forgetGuards();
    $tok = test()->postJson(api('oauth/token'), ['grant_type' => 'authorization_code', 'client_id' => $clientId, 'client_secret' => $secret, 'code' => $code, 'redirect_uri' => 'https://app.example.com/callback', 'code_verifier' => $verifier])
        ->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json();
    expect($tok['token_type'])->toBe('Bearer')->and($tok['scope'])->toBe('org.view')->and($tok['expires_in'])->toBe(3600);
    app('auth')->forgetGuards();
    test()->getJson(api("organizations/{$this->org}"), $this->bearer($tok['access_token']))->assertOk()->assertJsonPath('data.permissions', ['org.view']);
    app('auth')->forgetGuards();
    test()->getJson(api("organizations/{$this->org}/services"), $this->bearer($tok['access_token']))->assertStatus(403);   // not granted
    app('auth')->forgetGuards();
    test()->getJson(api("organizations/{$this->org}/developer/logs"), $this->bearer($tok['access_token']))->assertStatus(403);
    expect(ApiRequestLog::query()->where('kind', 'oauth')->count())->toBeGreaterThanOrEqual(2);

    // Refresh rotates: the old access and refresh tokens stop working.
    app('auth')->forgetGuards();
    $new = test()->postJson(api('oauth/token'), ['grant_type' => 'refresh_token', 'client_id' => $clientId, 'client_secret' => $secret, 'refresh_token' => $tok['refresh_token']])->assertOk()->json();
    expect($new['refresh_token'])->not->toBe($tok['refresh_token']);
    app('auth')->forgetGuards();
    test()->getJson(api("organizations/{$this->org}"), $this->bearer($tok['access_token']))->assertStatus(401);
    // Replaying the already-used refresh token is treated as theft: the whole grant dies.
    app('auth')->forgetGuards();
    test()->postJson(api('oauth/token'), ['grant_type' => 'refresh_token', 'client_id' => $clientId, 'client_secret' => $secret, 'refresh_token' => $tok['refresh_token']])->assertStatus(400)->assertJsonPath('code', 'oauth.invalid_grant');
    app('auth')->forgetGuards();
    test()->getJson(api("organizations/{$this->org}"), $this->bearer($new['access_token']))->assertStatus(401);
});

it('refuses wrong PKCE verifiers, replayed codes, wrong redirects, bad secrets, and scope escalation', function () {
    [$clientId, $secret] = dvClient($this->org, $this->h);
    [$verifier, $challenge] = dvPkce();
    $body = fn (string $code, array $o = []) => $o + ['grant_type' => 'authorization_code', 'client_id' => $clientId, 'client_secret' => $secret, 'code' => $code, 'redirect_uri' => 'https://app.example.com/callback', 'code_verifier' => $verifier];

    $c1 = dvCode($this->org, $this->h, $clientId, $challenge);
    app('auth')->forgetGuards();
    test()->postJson(api('oauth/token'), $body($c1, ['code_verifier' => str_repeat('a', 64)]))->assertStatus(400)->assertJsonPath('code', 'oauth.invalid_grant');
    $c2 = dvCode($this->org, $this->h, $clientId, $challenge);
    app('auth')->forgetGuards();
    test()->postJson(api('oauth/token'), $body($c2, ['client_secret' => 'ncs_wrong']))->assertStatus(401)->assertJsonPath('code', 'oauth.invalid_client');
    app('auth')->forgetGuards();
    test()->postJson(api('oauth/token'), $body($c2, ['redirect_uri' => 'https://evil.example.com/callback']))->assertStatus(400);
    app('auth')->forgetGuards();
    test()->postJson(api('oauth/token'), $body($c2))->assertOk();
    app('auth')->forgetGuards();
    test()->postJson(api('oauth/token'), $body($c2))->assertStatus(400);   // single use
    app('auth')->forgetGuards();

    $post = fn (array $o) => test()->postJson(api("organizations/{$this->org}/developer/oauth/authorize"), $o + ['client_id' => $clientId, 'redirect_uri' => 'https://app.example.com/callback', 'scopes' => ['org.view'], 'code_challenge' => $challenge, 'code_challenge_method' => 'S256'], $this->h);
    $post(['redirect_uri' => 'https://evil.example.com/callback'])->assertStatus(422)->assertJsonPath('code', 'oauth.redirect_mismatch');
    app('auth')->forgetGuards();
    $post(['scopes' => ['billing.view']])->assertStatus(422)->assertJsonPath('code', 'oauth.scope_invalid');      // beyond what the app registered
    app('auth')->forgetGuards();
    $post(['code_challenge_method' => 'plain'])->assertStatus(422);                                               // PKCE is mandatory
    app('auth')->forgetGuards();
    $post(['code_challenge' => 'short'])->assertStatus(422);
    // Powerful permissions can never be registered or granted.
    app('auth')->forgetGuards();
    test()->postJson(api("organizations/{$this->org}/developer/oauth/clients"), ['name' => 'x', 'redirect_uris' => ['https://a.example.com/cb'], 'scopes' => ['api_tokens.manage']], $this->h)->assertStatus(403);
    app('auth')->forgetGuards();
    foreach (['http://evil.example.com/cb', 'https://a.example.com/cb#frag', 'javascript:alert(1)'] as $u) {
        test()->postJson(api("organizations/{$this->org}/developer/oauth/clients"), ['name' => 'x', 'redirect_uris' => [$u], 'scopes' => ['org.view']], $this->h)->assertStatus(422);
        app('auth')->forgetGuards();
    }
    test()->postJson(api("organizations/{$this->org}/developer/oauth/clients"), ['name' => 'local', 'redirect_uris' => ['http://localhost:8123/cb'], 'scopes' => ['org.view']], $this->h)->assertCreated();
});

it('never grants more than the approving member holds, and revoking an app kills its tokens at once', function () {
    $tech = $this->addMember($this->orgModel, 'technical');
    [$clientId, $secret, $cid] = dvClient($this->org, $this->h, ['scopes' => ['org.view', 'services.view', 'billing.view']]);
    app('auth')->forgetGuards();
    [$verifier, $challenge] = dvPkce();
    // The technical role cannot approve (it lacks api_tokens.manage), so a member cannot launder access through an app.
    test()->postJson(api("organizations/{$this->org}/developer/oauth/authorize"), ['client_id' => $clientId, 'redirect_uri' => 'https://app.example.com/callback', 'scopes' => ['billing.view'], 'code_challenge' => $challenge, 'code_challenge_method' => 'S256'], $this->bearer($this->signIn($tech)))->assertStatus(403);

    app('auth')->forgetGuards();
    $code = dvCode($this->org, $this->h, $clientId, $challenge, ['org.view']);
    app('auth')->forgetGuards();
    $tok = test()->postJson(api('oauth/token'), ['grant_type' => 'authorization_code', 'client_id' => $clientId, 'client_secret' => $secret, 'code' => $code, 'redirect_uri' => 'https://app.example.com/callback', 'code_verifier' => $verifier])->json();
    app('auth')->forgetGuards();
    test()->getJson(api("organizations/{$this->org}"), $this->bearer($tok['access_token']))->assertOk();
    app('auth')->forgetGuards();
    test()->deleteJson(api("organizations/{$this->org}/developer/oauth/clients/{$cid}"), [], $this->h)->assertNoContent();
    app('auth')->forgetGuards();
    test()->getJson(api("organizations/{$this->org}"), $this->bearer($tok['access_token']))->assertStatus(401);
    app('auth')->forgetGuards();
    test()->postJson(api('oauth/token'), ['grant_type' => 'refresh_token', 'client_id' => $clientId, 'client_secret' => $secret, 'refresh_token' => $tok['refresh_token']])->assertStatus(401);
    // The secret is shown once and stored only as a hash.
    expect((string) DB::table('oauth_clients')->value('secret_hash'))->not->toContain($secret)->toHaveLength(64);
    expect(DB::table('oauth_refresh_tokens')->pluck('token_hash')->implode(''))->not->toContain($tok['refresh_token']);
});

it('supports public PKCE clients without a secret and exposes the RFC 7009 revoke endpoint', function () {
    [$clientId, $secret, $cid] = dvClient($this->org, $this->h, ['confidential' => false]);
    expect($secret)->toBeNull();
    [$verifier, $challenge] = dvPkce();
    $code = dvCode($this->org, $this->h, $clientId, $challenge);
    app('auth')->forgetGuards();
    $tok = test()->postJson(api('oauth/token'), ['grant_type' => 'authorization_code', 'client_id' => $clientId, 'code' => $code, 'redirect_uri' => 'https://app.example.com/callback', 'code_verifier' => $verifier])->assertOk()->json();
    app('auth')->forgetGuards();
    test()->postJson(api('oauth/revoke'), ['token' => $tok['access_token']])->assertOk();
    app('auth')->forgetGuards();
    test()->getJson(api("organizations/{$this->org}"), $this->bearer($tok['access_token']))->assertStatus(401);
    app('auth')->forgetGuards();
    test()->postJson(api('oauth/revoke'), ['token' => 'does-not-exist'])->assertOk();   // unknown tokens are not an error
});

it('documents the live API from the route table and gives copy-ready examples without any secret', function () {
    $cat = test()->getJson(api("organizations/{$this->org}/developer/catalog"), $this->h)->assertOk()->json('data');
    expect(collect($cat['endpoints'])->pluck('path')->all())->toContain('/organizations/{organization}/services')->not->toContain('/organizations/{organization}/api-tokens');
    expect(collect($cat['scopes'])->pluck('scope')->all())->toContain('services.view')->not->toContain('api_tokens.manage')->not->toContain('members.manage');
    expect(collect($cat['examples'])->pluck('language')->unique()->sort()->values()->all())->toBe(['bash', 'javascript', 'php', 'python']);
    expect(json_encode($cat))->not->toContain('ncl_api_'.str_repeat('a', 5))->and($cat['webhooks']['events'])->not->toBeEmpty();
    expect($cat['rate_limits']['default_per_minute'])->toBe(SettingsRegistry::int('integrations', 'api_default_rate_limit'));
});

it('keeps developer tools to members who may manage API tokens, and the platform view to staff', function () {
    $billing = $this->addMember($this->orgModel, 'billing');
    foreach (['overview', 'usage', 'logs', 'oauth/clients', 'webhooks'] as $p) {
        app('auth')->forgetGuards();
        test()->getJson(api("organizations/{$this->org}/developer/{$p}"), $this->bearer($this->signIn($billing)))->assertStatus(403);
    }
    $s = ordStaff('super-admin');
    test()->getJson(api('staff/integrations/developer/usage'), $s['h'])->assertOk()->assertJsonStructure(['data' => ['total', 'daily', 'top_organizations', 'oauth_apps']]);
    $none = ordStaff('content');
    test()->getJson(api('staff/integrations/developer/usage'), $none['h'])->assertStatus(403);
});

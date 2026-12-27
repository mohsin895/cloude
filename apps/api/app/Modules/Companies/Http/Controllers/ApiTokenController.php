<?php

declare(strict_types=1);

namespace App\Modules\Companies\Http\Controllers;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Core\Support\Time\TimePresenter;
use App\Modules\Companies\Services\OrganizationAccess;
use App\Modules\Companies\Services\OrganizationContext;
use App\Modules\Identity\Models\AccessToken;
use App\Modules\Identity\Models\User;
use App\Modules\Management\Services\SettingsRegistry;
use App\Modules\Security\Services\SecurityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Organisation-scoped API tokens for automation. A token is bound to one organisation, carries a subset
 * of its creator's permissions, always expires, and stops working if the creator leaves.
 */
final class ApiTokenController
{
    public function __construct(private readonly TimePresenter $time, private readonly SecurityLog $security) {}

    public function index(Request $request): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('api_tokens.manage');
        $tokens = AccessToken::query()->where(['kind' => 'api', 'organization_id' => $ctx->organization->id])->orderByDesc('created_at')->get();
        $names = User::query()->whereKey($tokens->pluck('tokenable_id')->unique())->pluck('name', 'id');

        return ApiResponse::ok($tokens->map(fn (AccessToken $t) => [
            'id' => $t->id, 'name' => $t->name, 'scopes' => $t->scopes(), 'created_by' => $names[$t->tokenable_id] ?? null,
            'last_used_at' => $t->last_used_at ? $this->time->iso($t->last_used_at) : null,
            'expires_at' => $t->expires_at ? $this->time->iso($t->expires_at) : null, 'expired' => $t->expires_at?->isPast() ?? false,
            'environment' => $t->environment, 'rate_limit_per_minute' => $t->rate_limit_per_minute, 'ip_allowlist' => $t->ip_allowlist ?? [], 'last_ip' => $t->last_ip,
            'created_at' => $this->time->iso($t->created_at),
        ])->values());
    }

    public function store(Request $request): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('api_tokens.manage');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'scopes' => ['required', 'array', 'min:1'],
            'scopes.*' => ['string', Rule::in(array_keys(OrganizationAccess::PERMISSIONS))],
            'expires_in_days' => ['required', 'integer', 'min:1', 'max:'.config('nelsis.security.sessions.api_token_max_days')],
            'environment' => ['sometimes', Rule::in(['live', 'sandbox'])],
            'rate_limit_per_minute' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:'.SettingsRegistry::int('integrations', 'api_max_rate_limit')],
            'ip_allowlist' => ['sometimes', 'nullable', 'array', 'max:10'], 'ip_allowlist.*' => ['string', 'max:49'],
        ]);
        $env = $data['environment'] ?? 'live';
        if ($env === 'sandbox' && ! SettingsRegistry::get('integrations', 'sandbox_enabled')) {
            throw ApiException::make('api.sandbox_disabled', 'The developer sandbox is switched off.', 403);
        }
        $allow = $this->allowlist($data['ip_allowlist'] ?? null);
        // Never more than the creator has, and never the power to manage people, ownership or tokens.
        $forbidden = ['members.manage', 'ownership.transfer', 'org.delete', 'api_tokens.manage'];
        $denied = array_values(array_diff($data['scopes'], array_diff($ctx->permissions, $forbidden)));
        if ($denied !== []) {
            throw ApiException::make('organization.scope_not_allowed', 'You cannot grant: '.implode(', ', $denied).'.', 403, ['scopes' => $denied]);
        }

        /** @var User $user */
        $user = $request->user();
        $plain = ($env === 'sandbox' ? (string) config('nelsis.integrations.sandbox_prefix') : 'ncl_api_').Str::random(48);
        /** @var AccessToken $token */
        $token = $user->tokens()->create([
            'name' => $data['name'], 'token' => hash('sha256', $plain), 'kind' => 'api', 'organization_id' => $ctx->organization->id,
            'environment' => $env, 'rate_limit_per_minute' => $data['rate_limit_per_minute'] ?? null, 'ip_allowlist' => $allow,
            'abilities' => array_merge(['customer', 'api'], array_map(fn ($s) => 'scope:'.$s, array_values(array_unique($data['scopes'])))),
            'expires_at' => now()->addDays((int) $data['expires_in_days']), 'auth_method' => 'api_token',
            'ip_address' => $request->ip(), 'user_agent' => mb_substr((string) $request->userAgent(), 0, 500) ?: null,
        ]);
        $this->security->event('api_token.created', $user, $request, 'warning', ['organization_id' => $ctx->organization->id, 'token_id' => $token->id, 'scopes' => $data['scopes']]);

        return ApiResponse::created([
            'id' => $token->id, 'name' => $token->name, 'scopes' => $token->scopes(),
            'expires_at' => $this->time->iso($token->expires_at), 'environment' => $env,
            'token' => $token->id.'|'.$plain, // shown once
        ]);
    }

    /** Changing a key's limit or allowed addresses does not need a new key. */
    public function update(Request $request, string $organization, int $token): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('api_tokens.manage');
        $t = AccessToken::query()->whereKey($token)->whereIn('kind', ['api'])->where('organization_id', $ctx->organization->id)->first();
        if (! $t) {
            throw ApiException::make('api_token.not_found', 'Token not found.', 404);
        }
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:100'], 'rate_limit_per_minute' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:'.SettingsRegistry::int('integrations', 'api_max_rate_limit')],
            'ip_allowlist' => ['sometimes', 'nullable', 'array', 'max:10'], 'ip_allowlist.*' => ['string', 'max:49'],
        ]);
        $t->forceFill(array_filter([
            'name' => $data['name'] ?? null,
        ]) + (array_key_exists('rate_limit_per_minute', $data) ? ['rate_limit_per_minute' => $data['rate_limit_per_minute']] : []) + (array_key_exists('ip_allowlist', $data) ? ['ip_allowlist' => $this->allowlist($data['ip_allowlist'])] : []))->save();
        $this->security->event('api_token.updated', $request->user(), $request, 'info', ['token_id' => $t->id]);

        return ApiResponse::ok(['id' => $t->id, 'name' => $t->name, 'rate_limit_per_minute' => $t->rate_limit_per_minute, 'ip_allowlist' => $t->ip_allowlist ?? []]);
    }

    /**
     * @param  list<string>|null  $rules
     * @return list<string>|null
     */
    private function allowlist(?array $rules): ?array
    {
        if ($rules === null || $rules === []) {
            return null;
        }
        foreach ($rules as $r) {
            [$ip, $bits] = array_pad(explode('/', $r, 2), 2, null);
            $v6 = str_contains($ip, ':');
            if (! filter_var($ip, FILTER_VALIDATE_IP) || ($bits !== null && (! ctype_digit($bits) || (int) $bits > ($v6 ? 128 : 32)))) {
                throw ApiException::make('api_token.ip_invalid', "“{$r}” is not an IP address or CIDR range.", 422);
            }
        }

        return array_values(array_unique($rules));
    }

    public function destroy(Request $request, string $organization, int $token): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('api_tokens.manage');
        $deleted = AccessToken::query()->whereKey($token)->where(['kind' => 'api', 'organization_id' => $ctx->organization->id])->delete();
        if ($deleted === 0) {
            throw ApiException::make('api_token.not_found', 'Token not found.', 404);
        }
        $this->security->event('api_token.revoked', $request->user(), $request, 'warning', ['token_id' => $token]);

        return ApiResponse::noContent();
    }
}

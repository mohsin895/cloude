<?php

declare(strict_types=1);

namespace App\Modules\Identity\Services;

use App\Core\Database\AuthModel;
use App\Core\Support\Time\TimePresenter;
use App\Modules\Identity\Models\AccessToken;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Identity\Models\UserDevice;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Sessions are Sanctum tokens of kind "session". Each records the device, IP, user agent and how the
 * person authenticated. Revoking a session deletes its token, which ends it on the next request.
 */
final class SessionManager
{
    public function __construct(private readonly TimePresenter $time) {}

    /**
     * @param  list<string>  $abilities
     * @return array{token:string, token_type:string, expires_at:string|null, abilities:list<string>, session_id:int}
     */
    public function issue(AuthModel $owner, array $abilities, Request $request, ?UserDevice $device, string $authMethod, bool $mfaVerified, int $minutes, ?string $name = null): array
    {
        $plain = 'ncl_'.Str::random(48);
        $expires = now()->addMinutes($minutes);
        /** @var AccessToken $token */
        $token = $owner->tokens()->create([
            'name' => mb_substr($name ?? ($device instanceof UserDevice ? $device->label : UserAgent::parse($request->userAgent())['label']), 0, 100),
            'token' => hash('sha256', $plain),
            'abilities' => $abilities,
            'expires_at' => $expires,
            'kind' => 'session',
            'auth_method' => $authMethod,
            'user_device_id' => $device?->id,
            'ip_address' => $request->ip(),
            'last_ip' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 500) ?: null,
            'mfa_verified' => $mfaVerified,
        ]);

        return [
            'token' => $token->id.'|'.$plain,
            'token_type' => 'Bearer',
            'expires_at' => $expires->utc()->toIso8601ZuluString(),
            'abilities' => $abilities,
            'session_id' => $token->id,
        ];
    }

    /** @return Collection<int, array<string, mixed>> */
    public function list(AuthModel $owner, ?AccessToken $current): Collection
    {
        return AccessToken::query()
            ->where(['tokenable_type' => $owner->getMorphClass(), 'tokenable_id' => $owner->getKey(), 'kind' => 'session'])
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->with('device')->orderByDesc('last_used_at')->orderByDesc('id')->get()
            ->map(fn (AccessToken $t) => $this->present($t, $current));
    }

    /** @return array<string, mixed> */
    public function present(AccessToken $t, ?AccessToken $current = null): array
    {
        $ua = UserAgent::parse($t->user_agent);

        return [
            'id' => $t->id,
            'label' => $t->device instanceof UserDevice ? $t->device->label : $ua['label'],
            'device_id' => $t->user_device_id,
            'browser' => $ua['browser'],
            'platform' => $ua['platform'],
            'ip_address' => $t->last_ip ?? $t->ip_address,
            'auth_method' => $t->auth_method,
            'mfa_verified' => $t->mfa_verified,
            'current' => $current !== null && $current->id === $t->id,
            'created_at' => $t->created_at ? $this->time->iso($t->created_at) : null,
            'last_used_at' => $t->last_used_at ? $this->time->iso($t->last_used_at) : null,
            'expires_at' => $t->expires_at ? $this->time->iso($t->expires_at) : null,
        ];
    }

    public function revoke(AuthModel $owner, int $sessionId): bool
    {
        return AccessToken::query()->whereKey($sessionId)
            ->where(['tokenable_type' => $owner->getMorphClass(), 'tokenable_id' => $owner->getKey()])
            ->delete() === 1;
    }

    /** Revokes every session of the principal except $keep. API tokens are kept unless $includeApi. */
    public function revokeAll(AuthModel $owner, ?int $keep = null, bool $includeApi = false): int
    {
        return AccessToken::query()
            ->where(['tokenable_type' => $owner->getMorphClass(), 'tokenable_id' => $owner->getKey()])
            ->when(! $includeApi, fn ($q) => $q->where('kind', 'session'))
            ->when($keep !== null, fn ($q) => $q->whereKeyNot($keep))
            ->delete();
    }

    /** Sanctum validity hook: absolute expiry is checked by Sanctum; this adds the idle timeout. */
    public static function withinIdleLimit(AccessToken $token): bool
    {
        if ($token->kind !== 'session') {
            return true;
        }
        $minutes = $token->tokenable_type === (new StaffUser)->getMorphClass()
            ? (int) config('nelsis.security.sessions.staff_idle_minutes')
            : (int) config('nelsis.security.sessions.customer_idle_minutes');
        $last = $token->last_used_at ?? $token->created_at;

        return $last === null || $last->greaterThan(now()->subMinutes($minutes));
    }
}

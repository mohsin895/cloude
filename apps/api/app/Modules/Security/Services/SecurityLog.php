<?php

declare(strict_types=1);

namespace App\Modules\Security\Services;

use App\Modules\Security\Models\LoginAttempt;
use App\Modules\Security\Models\SecurityEvent;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/** Writes the append-only security tables (login_attempts, security_events) and the security log channel. */
final class SecurityLog
{
    public function loginAttempt(string $guard, string $email, Request $request, bool $succeeded, ?string $reason = null): void
    {
        LoginAttempt::query()->create([
            'guard' => $guard,
            'email' => $email,
            'ip' => $request->ip() ?? '0.0.0.0',
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 500) ?: null,
            'succeeded' => $succeeded,
            'failure_reason' => $reason,
            'attempted_at' => now(),
        ]);
    }

    /** @param array<string, mixed> $context */
    public function event(string $type, ?Model $actor, Request $request, string $severity = 'info', array $context = []): void
    {
        SecurityEvent::query()->create([
            'actor_type' => $actor?->getMorphClass(),
            'actor_id' => $actor?->getKey(),
            'type' => $type,
            'severity' => $severity,
            'ip' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 500) ?: null,
            'context' => $context ?: null,
        ]);
        logger()->channel('security')->info($type, ['actor' => $actor?->getKey(), 'severity' => $severity] + $context);
    }

    /** Failed password or MFA attempts for an account since a moment (lockout counting). */
    public function failuresSince(string $guard, string $email, \DateTimeInterface $since): int
    {
        return LoginAttempt::query()
            ->where('guard', $guard)->where('email', $email)->where('succeeded', false)
            ->whereIn('failure_reason', ['invalid_credentials', 'mfa_failed'])
            ->where('attempted_at', '>=', $since)
            ->count();
    }

    public function lastSuccessAt(string $guard, string $email): ?\DateTimeInterface
    {
        $at = LoginAttempt::query()->where(['guard' => $guard, 'email' => $email, 'succeeded' => true])->max('attempted_at');

        return $at ? CarbonImmutable::parse($at) : null;
    }
}

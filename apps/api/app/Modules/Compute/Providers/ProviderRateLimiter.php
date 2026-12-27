<?php

declare(strict_types=1);

namespace App\Modules\Compute\Providers;

use App\Modules\Providers\Models\ProviderAccount;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Two layers keep us inside a provider's limits: our own per-account request budget (one minute
 * window, `requests_per_minute`), and the provider's own signal (429, Retry-After, RateLimit-Reset)
 * stored as `rate_limited_until`. Either one makes the caller wait; neither uses up an attempt.
 */
final class ProviderRateLimiter
{
    public static function acquire(ProviderAccount $account): void
    {
        $until = $account->rate_limited_until;
        if ($until && $until->isFuture()) {
            throw ComputeException::rateLimited((int) max(1, now()->diffInSeconds($until, false)), $account->label);
        }
        $key = 'compute-rl:'.$account->id;
        if (! RateLimiter::attempt($key, max(1, (int) $account->requests_per_minute), static fn () => true, 60)) {
            throw ComputeException::rateLimited(max(1, RateLimiter::availableIn($key)), $account->label);
        }
    }

    public static function backOff(ProviderAccount $account, int $seconds): void
    {
        $account->forceFill(['rate_limited_until' => now()->addSeconds(max(1, $seconds))])->saveQuietly();
    }
}

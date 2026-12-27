<?php

declare(strict_types=1);

namespace App\Core\Support;

final class RateLimits
{
    /** Scales a generic limit by RATE_LIMIT_MULTIPLIER (load tests, trusted partner traffic). Never used for sign-in, payment or webhook limiters. */
    public static function n(int $perPeriod): int
    {
        return max(1, (int) round($perPeriod * max(0.1, (float) config('nelsis.security.rate_limit_multiplier', 1.0))));
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Identity\Services;

/** Small, dependency-free user-agent summary for device lists ("Chrome on Windows"). Not for security decisions. */
final class UserAgent
{
    /** @return array{browser: string|null, platform: string|null, label: string} */
    public static function parse(?string $ua): array
    {
        $ua = (string) $ua;
        $browser = match (true) {
            $ua === '' => null,
            str_contains($ua, 'Edg/') => 'Edge',
            str_contains($ua, 'OPR/') || str_contains($ua, 'Opera') => 'Opera',
            str_contains($ua, 'SamsungBrowser') => 'Samsung Internet',
            str_contains($ua, 'Firefox/') || str_contains($ua, 'FxiOS') => 'Firefox',
            str_contains($ua, 'CriOS') || (str_contains($ua, 'Chrome/') && ! str_contains($ua, 'Chromium')) => 'Chrome',
            str_contains($ua, 'Chromium') => 'Chromium',
            str_contains($ua, 'Safari/') && str_contains($ua, 'Version/') => 'Safari',
            str_contains($ua, 'curl/') => 'curl',
            default => 'Unknown browser',
        };
        $platform = match (true) {
            $ua === '' => null,
            str_contains($ua, 'iPhone') => 'iPhone',
            str_contains($ua, 'iPad') => 'iPad',
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'CrOS') => 'ChromeOS',
            str_contains($ua, 'Mac OS X') || str_contains($ua, 'Macintosh') => 'macOS',
            str_contains($ua, 'Linux') => 'Linux',
            default => null,
        };
        $label = $browser === null ? 'Unknown device' : ($platform ? "{$browser} on {$platform}" : $browser);

        return ['browser' => $browser, 'platform' => $platform, 'label' => $label];
    }
}

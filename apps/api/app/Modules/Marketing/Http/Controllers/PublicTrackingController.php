<?php

declare(strict_types=1);

namespace App\Modules\Marketing\Http\Controllers;

use App\Core\Http\ApiResponse;
use App\Modules\Management\Services\SettingsRegistry;
use Illuminate\Http\JsonResponse;

/**
 * What the website needs to load analytics and advertising tags: public identifiers only. Secrets never appear here. While tracking is
 * switched off (the default) every field is null, so a site with no configuration loads nothing.
 */
final class PublicTrackingController
{
    public function __invoke(): JsonResponse
    {
        $on = (bool) SettingsRegistry::get('tracking', 'enabled');
        $id = fn (string $key, string $re): ?string => $on && is_string($v = SettingsRegistry::get('tracking', $key)) && preg_match($re, $v) ? $v : null;

        return ApiResponse::ok([
            'enabled' => $on,
            'gtm_id' => $id('gtm_id', '/^GTM-[A-Z0-9]{4,10}$/'),
            'ga4_id' => $id('ga4_id', '/^G-[A-Z0-9]{6,12}$/'),
            'google_ads_id' => $id('google_ads_id', '/^AW-[0-9]{6,12}$/'),
            'meta_pixel_id' => $id('meta_pixel_id', '/^[0-9]{8,20}$/'),
        ]);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Administration\Http\Controllers;

use App\Core\Http\ApiResponse;
use App\Modules\Administration\Services\SiteSettings;
use Illuminate\Http\JsonResponse;

final class PublicSiteController
{
    public function __invoke(SiteSettings $settings): JsonResponse
    {
        return ApiResponse::ok($settings->publicConfig());
    }
}

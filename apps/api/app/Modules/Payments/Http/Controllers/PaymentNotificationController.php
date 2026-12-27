<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers;

use App\Core\Http\ApiResponse;
use App\Modules\Payments\Services\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Server-to-server notifications from payment providers (no session; each driver checks authenticity). */
final class PaymentNotificationController
{
    public function __construct(private readonly PaymentService $payments) {}

    public function __invoke(Request $request, string $gateway): JsonResponse
    {
        return ApiResponse::ok($this->payments->notification($gateway, $request));
    }
}

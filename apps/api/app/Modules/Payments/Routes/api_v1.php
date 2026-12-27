<?php

declare(strict_types=1);

use App\Modules\Payments\Http\Controllers\Admin\PaymentAdminController;
use App\Modules\Payments\Http\Controllers\Admin\PaymentGatewayAdminController;
use App\Modules\Payments\Http\Controllers\PaymentNotificationController;
use App\Modules\Payments\Http\Controllers\PaymentReturnController;
use App\Modules\Payments\Http\Controllers\SandboxController;
use Illuminate\Support\Facades\Route;

/*
 * Provider notifications (server to server; drivers check authenticity), the development payment
 * sandbox (404 unless enabled in local/testing) and payment method settings.
 */
Route::post('payments/notifications/{gateway}', PaymentNotificationController::class)->middleware('throttle:payment-notifications')->name('payments.notifications');

// Providers that answer with a POST send the customer here (see PaymentReturnController).
Route::match(['get', 'post'], 'payments/return/{gateway}/{payment}/{outcome}', PaymentReturnController::class)->whereIn('outcome', ['success', 'fail', 'cancel'])->middleware('throttle:payment-notifications')->name('payments.return');

Route::prefix('payments/sandbox')->as('payments.sandbox.')->middleware(['site.key', 'throttle:payments'])->group(function () {
    Route::get('{token}', [SandboxController::class, 'show'])->name('show');
    Route::post('{token}', [SandboxController::class, 'complete'])->name('complete');
});

Route::prefix('staff/payment-gateways')->as('staff.payment-gateways.')->middleware(['auth:sanctum', 'actor:staff', 'staff.ip', 'staff.mfa', 'staff.activity', 'permission:system.settings'])->group(function () {
    Route::get('/', [PaymentGatewayAdminController::class, 'index'])->name('index');
    Route::patch('{gateway}', [PaymentGatewayAdminController::class, 'update'])->name('update');
    Route::post('{gateway}/health', [PaymentGatewayAdminController::class, 'checkHealth'])->middleware('throttle:20,1')->name('health');
    Route::post('{gateway}/go-live', [PaymentGatewayAdminController::class, 'goLive'])->middleware('throttle:6,1')->name('go-live');
});

// Payment review: every payment, the notifications received, and the actions that settle doubt.
Route::prefix('staff/payments')->as('staff.payments.')->middleware(['auth:sanctum', 'actor:staff', 'staff.ip', 'staff.mfa', 'staff.activity'])->group(function () {
    Route::middleware('permission:payments.view')->group(function () {
        Route::get('/', [PaymentAdminController::class, 'index'])->name('index');
        Route::get('events', [PaymentAdminController::class, 'events'])->name('events');
        Route::get('{payment}', [PaymentAdminController::class, 'show'])->name('show');
    });
    Route::middleware('permission:payments.verify')->group(function () {
        Route::post('{payment}/recheck', [PaymentAdminController::class, 'recheck'])->middleware('throttle:30,1')->name('recheck');
        Route::post('{payment}/review/clear', [PaymentAdminController::class, 'clearReview'])->name('review.clear');
    });
    Route::post('refunds/{refund}/retry', [PaymentAdminController::class, 'retryRefund'])->middleware(['permission:refunds.approve', 'throttle:20,1'])->name('refunds.retry');
});

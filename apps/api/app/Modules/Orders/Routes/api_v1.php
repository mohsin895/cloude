<?php

declare(strict_types=1);

use App\Modules\Orders\Http\Controllers\Admin\OrderAdminController;
use App\Modules\Orders\Http\Controllers\CartController;
use App\Modules\Orders\Http\Controllers\OrderController;
use Illuminate\Support\Facades\Route;

/*
 * Cart (guests and customers), checkout and order tracking (organisation members), and staff order
 * management. Money-moving POSTs require an Idempotency-Key.
 */
Route::prefix('cart')->as('cart.')->middleware(['site.key', 'throttle:cart'])->group(function () {
    Route::get('/', [CartController::class, 'show'])->name('show');
    Route::patch('/', [CartController::class, 'update'])->name('update');
    Route::post('items', [CartController::class, 'add'])->name('items.add');
    Route::patch('items/{item}', [CartController::class, 'updateItem'])->name('items.update');
    Route::delete('items/{item}', [CartController::class, 'removeItem'])->name('items.remove');
    Route::post('claim', [CartController::class, 'claim'])->middleware(['auth:sanctum', 'actor:customer'])->name('claim');
});

Route::middleware(['auth:sanctum', 'actor:customer', 'org.member'])->prefix('organizations/{organization}')->as('orders.')->group(function () {
    Route::get('checkout', [OrderController::class, 'checkoutOptions'])->name('checkout.options');
    Route::post('checkout', [OrderController::class, 'checkout'])->middleware(['throttle:checkout', 'idempotent'])->name('checkout');
    Route::get('orders', [OrderController::class, 'index'])->name('index');
    Route::get('orders/{order}', [OrderController::class, 'show'])->name('show');
    Route::post('orders/{order}/cancel', [OrderController::class, 'cancel'])->name('cancel');
    Route::post('orders/{order}/payments', [OrderController::class, 'pay'])->middleware(['throttle:payments', 'idempotent'])->name('pay');
    Route::post('orders/{order}/payments/{payment}/check', [OrderController::class, 'checkPayment'])->middleware('throttle:payments')->name('payments.check');
    Route::post('orders/{order}/payments/{payment}/bank-transfer', [OrderController::class, 'reportTransfer'])->middleware('throttle:payments')->name('payments.transfer');
});

Route::prefix('staff/orders')->as('staff.orders.')->middleware(['auth:sanctum', 'actor:staff', 'staff.ip', 'staff.mfa', 'staff.activity'])->group(function () {
    Route::middleware('permission:orders.view')->group(function () {
        Route::get('overview', [OrderAdminController::class, 'overview'])->name('overview');
        Route::get('/', [OrderAdminController::class, 'index'])->name('index');
        Route::get('{order}', [OrderAdminController::class, 'show'])->name('show');
        Route::get('{order}/trace', [OrderAdminController::class, 'trace'])->name('trace');
    });
    Route::middleware('permission:orders.manage')->group(function () {
        Route::post('{order}/cancel', [OrderAdminController::class, 'cancel'])->name('cancel');
        Route::post('{order}/hold', [OrderAdminController::class, 'hold'])->name('hold');
        Route::post('{order}/release', [OrderAdminController::class, 'release'])->name('release');
        Route::post('{order}/notes', [OrderAdminController::class, 'note'])->name('notes');
    });
    Route::middleware('permission:payments.verify')->group(function () {
        Route::post('{order}/payments/{payment}/confirm', [OrderAdminController::class, 'confirmPayment'])->name('payments.confirm');
        Route::post('{order}/payments/{payment}/reject', [OrderAdminController::class, 'rejectPayment'])->name('payments.reject');
        Route::post('{order}/payments/{payment}/review', [OrderAdminController::class, 'clearReview'])->name('payments.review');
    });
    Route::middleware('permission:services.manage')->group(function () {
        Route::post('{order}/items/{item}/complete', [OrderAdminController::class, 'completeItem'])->name('items.complete');
        Route::post('{order}/items/{item}/fail', [OrderAdminController::class, 'failItem'])->name('items.fail');
        Route::post('{order}/items/{item}/retry', [OrderAdminController::class, 'retryItem'])->name('items.retry');
    });
    Route::post('{order}/refunds', [OrderAdminController::class, 'requestRefund'])->middleware('permission:refunds.request')->name('refunds.request');
    Route::middleware('permission:refunds.approve')->group(function () {
        Route::post('{order}/refunds/{refund}/decision', [OrderAdminController::class, 'decideRefund'])->name('refunds.decide');
        Route::post('{order}/refunds/{refund}/sent', [OrderAdminController::class, 'refundSent'])->name('refunds.sent');
    });
});

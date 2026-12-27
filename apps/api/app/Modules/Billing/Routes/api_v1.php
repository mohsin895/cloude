<?php

declare(strict_types=1);

use App\Modules\Billing\Http\Controllers\Admin\FinanceAdminController as F;
use App\Modules\Billing\Http\Controllers\Admin\InvoiceAdminController as I;
use App\Modules\Billing\Http\Controllers\PortalBillingController as P;
use Illuminate\Support\Facades\Route;

/*
 * Billing: customer self-service inside /organizations/{organization}/billing, and the staff finance
 * console under /staff/billing. Money-moving POSTs need an Idempotency-Key.
 */
Route::middleware(['auth:sanctum', 'actor:customer', 'org.member'])->prefix('organizations/{organization}/billing')->as('portal.billing.')->group(function () {
    Route::get('invoices/{invoice}/pdf', [P::class, 'invoicePdf'])->middleware('throttle:60,1')->name('invoices.pdf');
    Route::get('credit-notes/{note}/pdf', [P::class, 'creditNotePdf'])->middleware('throttle:60,1')->name('credit_notes.pdf');
    Route::post('invoices/{invoice}/pay', [P::class, 'pay'])->middleware(['throttle:payments', 'idempotent'])->name('invoices.pay');
    Route::post('invoices/{invoice}/payments/{payment}/check', [P::class, 'checkPayment'])->middleware('throttle:payments')->name('invoices.payments.check');
    Route::post('invoices/{invoice}/payments/{payment}/bank-transfer', [P::class, 'reportTransfer'])->middleware('throttle:payments')->name('invoices.payments.transfer');
    Route::post('invoices/{invoice}/resend', [P::class, 'resend'])->middleware('throttle:10,1')->name('invoices.resend');
    Route::post('wallet/deposits', [P::class, 'deposit'])->middleware(['throttle:payments', 'idempotent'])->name('wallet.deposit');
    Route::get('subscriptions/{subscription}', [P::class, 'subscription'])->name('subscriptions.show');
    Route::post('subscriptions/{subscription}/change-preview', [P::class, 'previewChange'])->middleware('throttle:60,1')->name('subscriptions.preview');
    Route::post('subscriptions/{subscription}/change', [P::class, 'changePlan'])->middleware(['throttle:payments', 'idempotent'])->name('subscriptions.change');
    Route::delete('subscriptions/{subscription}/schedules/{schedule}', [P::class, 'cancelSchedule'])->name('subscriptions.schedules.cancel');
    Route::get('settings', [P::class, 'settings'])->name('settings');
    Route::patch('settings', [P::class, 'settings'])->name('settings.update');
});

Route::prefix('staff/billing')->as('staff.billing.')->middleware(['auth:sanctum', 'actor:staff', 'staff.ip', 'staff.mfa', 'staff.activity'])->group(function () {
    Route::middleware('permission:billing.view')->group(function () {
        Route::get('invoices', [I::class, 'index'])->name('invoices.index');
        Route::get('invoices/{invoice}', [I::class, 'show'])->name('invoices.show');
        Route::get('invoices/{invoice}/pdf', [I::class, 'pdf'])->name('invoices.pdf');
        Route::get('organizations', [F::class, 'organizations'])->name('organizations');
        Route::get('subscriptions', [F::class, 'subscriptions'])->name('subscriptions.index');
        Route::get('subscriptions/{subscription}', [F::class, 'subscription'])->name('subscriptions.show');
        Route::get('wallets/{organization}', [F::class, 'wallet'])->name('wallets.show');
        Route::get('metered-prices', [F::class, 'meteredPrices'])->name('metered.index');
        Route::get('recurring', [F::class, 'templates'])->name('recurring.index');
        Route::get('policy', [F::class, 'policy'])->name('policy');
        Route::get('exchange-rates', [F::class, 'rates'])->name('rates.index');
        Route::get('currencies', [F::class, 'currencies'])->name('currencies.index');
        Route::get('runs', [F::class, 'runs'])->name('runs.index');
    });
    Route::middleware('permission:billing.manage')->group(function () {
        Route::post('invoices', [I::class, 'store'])->middleware('idempotent')->name('invoices.store');
        Route::post('invoices/{invoice}/issue', [I::class, 'issue'])->name('invoices.issue');
        Route::post('invoices/{invoice}/void', [I::class, 'void'])->name('invoices.void');
        Route::post('invoices/{invoice}/credit-notes', [I::class, 'creditNote'])->middleware('idempotent')->name('invoices.credit');
        Route::post('invoices/{invoice}/extend', [I::class, 'extend'])->name('invoices.extend');
        Route::post('invoices/{invoice}/resend', [I::class, 'resend'])->middleware('throttle:20,1')->name('invoices.resend');
        Route::post('subscriptions/{subscription}/renew', [F::class, 'renewNow'])->name('subscriptions.renew');
        Route::post('subscriptions/{subscription}/grace', [F::class, 'grace'])->name('subscriptions.grace');
        Route::post('subscriptions/{subscription}/change', [F::class, 'changePlan'])->name('subscriptions.change');
        Route::post('subscriptions/{subscription}/reinstate', [F::class, 'reinstate'])->name('subscriptions.reinstate');
        Route::post('usage', [F::class, 'recordUsage'])->name('usage.store');
        Route::post('metered-prices', [F::class, 'storeMeteredPrice'])->name('metered.store');
        Route::post('recurring', [F::class, 'storeTemplate'])->name('recurring.store');
        Route::patch('recurring/{template}', [F::class, 'toggleTemplate'])->name('recurring.toggle');
        Route::put('policy', [F::class, 'policy'])->name('policy.update');
        Route::post('exchange-rates', [F::class, 'storeRate'])->name('rates.store');
        Route::post('runs', [F::class, 'runNow'])->middleware('throttle:6,1')->name('runs.store');
    });
    Route::middleware('permission:wallets.adjust')->group(function () {
        Route::post('wallets/{organization}/credits', [F::class, 'grantCredit'])->name('wallets.credit');
        Route::post('wallets/{organization}/credits/{transaction}/reverse', [F::class, 'reverseCredit'])->name('wallets.reverse');
    });
    Route::patch('currencies/{code}', [F::class, 'updateCurrency'])->middleware('permission:system.settings')->name('currencies.update');
    Route::get('analytics', [F::class, 'analytics'])->middleware('permission:analytics.view')->name('analytics');
    Route::middleware('permission:payments.view')->group(function () {
        Route::get('reconciliation/integrity', [F::class, 'integrity'])->name('reconciliation.integrity');
        Route::get('reconciliation/statements', [F::class, 'statements'])->name('reconciliation.statements');
        Route::get('reconciliation/statements/{run}', [F::class, 'statement'])->name('reconciliation.statement');
    });
    Route::middleware('permission:payments.verify')->group(function () {
        Route::post('reconciliation/statements', [F::class, 'importStatement'])->name('reconciliation.import');
        Route::post('reconciliation/items/{item}/resolve', [F::class, 'resolveItem'])->name('reconciliation.resolve');
        Route::post('invoices/{invoice}/payments/{payment}/confirm', [I::class, 'confirmTransfer'])->name('invoices.payments.confirm');
        Route::post('invoices/{invoice}/payments/{payment}/reject', [I::class, 'rejectTransfer'])->name('invoices.payments.reject');
    });
    Route::post('invoices/{invoice}/refunds', [I::class, 'requestRefund'])->middleware('permission:refunds.request')->name('invoices.refunds.request');
    Route::middleware('permission:refunds.approve')->group(function () {
        Route::post('invoices/{invoice}/refunds/{refund}/decision', [I::class, 'decideRefund'])->name('invoices.refunds.decide');
        Route::post('invoices/{invoice}/refunds/{refund}/sent', [I::class, 'refundSent'])->name('invoices.refunds.sent');
    });
    Route::get('exports/{report}', [F::class, 'export'])->middleware(['permission:billing.export', 'throttle:20,1'])->name('exports');
});

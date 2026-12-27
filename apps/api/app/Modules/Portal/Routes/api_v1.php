<?php

declare(strict_types=1);

use App\Modules\Portal\Http\Controllers\BillingController;
use App\Modules\Portal\Http\Controllers\DashboardController;
use App\Modules\Portal\Http\Controllers\DnsController;
use App\Modules\Portal\Http\Controllers\DomainController;
use App\Modules\Portal\Http\Controllers\EmailController;
use App\Modules\Portal\Http\Controllers\QuoteController;
use App\Modules\Portal\Http\Controllers\ServiceController;
use App\Modules\Portal\Http\Controllers\SupportController;
use Illuminate\Support\Facades\Route;

/*
 * Customer control panel API. Every route is inside /organizations/{organization} behind org.member:
 * the caller must belong to the organisation, each controller checks the role permission it needs, and
 * every query is filtered by the organisation id. Interactive sessions and scoped API tokens both work.
 */
Route::middleware(['auth:sanctum', 'actor:customer', 'org.member'])->prefix('organizations/{organization}')->as('portal.')->group(function () {
    Route::get('dashboard', DashboardController::class)->name('dashboard');

    Route::get('services', [ServiceController::class, 'index'])->name('services.index');
    Route::get('services/{service}', [ServiceController::class, 'show'])->name('services.show');
    Route::get('services/{service}/usage', [ServiceController::class, 'usage'])->name('services.usage');
    Route::post('services/{service}/actions', [ServiceController::class, 'action'])->middleware('throttle:30,1')->name('services.action');
    Route::post('services/{service}/cancellation', [ServiceController::class, 'requestCancellation'])->name('services.cancel');
    Route::delete('services/{service}/cancellation', [ServiceController::class, 'withdrawCancellation'])->name('services.cancel.withdraw');

    Route::get('domains', [DomainController::class, 'index'])->name('domains.index');
    Route::get('domains/{domain}', [DomainController::class, 'show'])->name('domains.show');
    Route::patch('domains/{domain}', [DomainController::class, 'update'])->name('domains.update');

    Route::get('dns/zones', [DnsController::class, 'zones'])->name('dns.zones');
    Route::get('dns/zones/{zone}/records', [DnsController::class, 'records'])->name('dns.records');
    Route::post('dns/zones/{zone}/records', [DnsController::class, 'store'])->middleware('throttle:60,1')->name('dns.records.store');
    Route::patch('dns/zones/{zone}/records/{record}', [DnsController::class, 'update'])->name('dns.records.update');
    Route::delete('dns/zones/{zone}/records/{record}', [DnsController::class, 'destroy'])->name('dns.records.destroy');

    Route::get('email/domains', [EmailController::class, 'domains'])->name('email.domains');
    Route::get('email/domains/{domain}/mailboxes', [EmailController::class, 'mailboxes'])->name('email.mailboxes');

    Route::prefix('billing')->as('billing.')->group(function () {
        Route::get('summary', [BillingController::class, 'summary'])->name('summary');
        Route::get('spending', [BillingController::class, 'spending'])->name('spending');
        Route::get('invoices', [BillingController::class, 'invoices'])->name('invoices');
        Route::get('invoices/{invoice}', [BillingController::class, 'invoice'])->name('invoices.show');
        Route::get('payments', [BillingController::class, 'payments'])->name('payments');
        Route::get('wallet', [BillingController::class, 'wallet'])->name('wallet');
        Route::get('subscriptions', [BillingController::class, 'subscriptions'])->name('subscriptions');
        Route::patch('subscriptions/{subscription}', [BillingController::class, 'updateSubscription'])->name('subscriptions.update');
    });

    Route::get('quotes', [QuoteController::class, 'index'])->name('quotes.index');
    Route::get('quotes/{quote}', [QuoteController::class, 'show'])->name('quotes.show');
    Route::post('quotes/{quote}/decision', [QuoteController::class, 'decide'])->name('quotes.decide');

    Route::get('support/departments', [SupportController::class, 'departments'])->name('support.departments');
    Route::get('support/tickets', [SupportController::class, 'index'])->name('support.index');
    Route::post('support/tickets', [SupportController::class, 'store'])->middleware('throttle:20,60')->name('support.store');
    Route::get('support/tickets/{ticket}', [SupportController::class, 'show'])->name('support.show');
    Route::post('support/tickets/{ticket}/replies', [SupportController::class, 'reply'])->middleware('throttle:60,60')->name('support.reply');
    Route::post('support/tickets/{ticket}/close', [SupportController::class, 'close'])->name('support.close');
    Route::post('support/tickets/{ticket}/survey', [SupportController::class, 'survey'])->middleware('throttle:20,60')->name('support.survey');
    Route::get('support/tickets/{ticket}/attachments/{attachment}', [SupportController::class, 'attachment'])->middleware('throttle:120,1')->name('support.attachment');
    Route::get('support/chats', [SupportController::class, 'chats'])->name('support.chats');
    Route::get('support/chats/{conversation}', [SupportController::class, 'chat'])->name('support.chat');
});

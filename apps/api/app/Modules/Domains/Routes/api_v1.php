<?php

declare(strict_types=1);

use App\Modules\Domains\Http\Controllers\Admin\DomainsAdminController as A;
use App\Modules\Domains\Http\Controllers\DomainWebhookController;
use App\Modules\Domains\Http\Controllers\PortalDomainsController as P;
use App\Modules\Domains\Http\Controllers\PublicDomainController;
use Illuminate\Support\Facades\Route;

Route::prefix('public')->as('public.')->group(function () {
    Route::get('tlds', [PublicDomainController::class, 'tlds'])->name('tlds');
    Route::middleware('throttle:domain-check')->group(function () {
        Route::post('domains/check', [PublicDomainController::class, 'check'])->name('domains.check');
        Route::post('domains/transfer-check', [PublicDomainController::class, 'transferCheck'])->name('domains.transfer-check');
    });
});

// Registrar webhooks (a hint to re-read a domain; see DomainWebhookController).
Route::post('webhooks/domains/{account}/{secret}', DomainWebhookController::class)->middleware('throttle:120,1')->name('domains.webhook');

/*
 * Domain management for customers (Phase 11). Reads need services.view, changes need domains.manage; each change is a queued registrar operation.
 */
Route::middleware(['auth:sanctum', 'actor:customer', 'org.member'])->prefix('organizations/{organization}')->as('portal.domains.')->group(function () {
    Route::get('domains/bulk/{batch}', [P::class, 'bulkShow'])->name('bulk.show');
    Route::get('domains/{domain}/operations', [P::class, 'operations'])->name('operations');
    Route::get('domains/{domain}/contacts', [P::class, 'contacts'])->name('contacts');
    Route::middleware(['throttle:30,1', 'idempotent'])->group(function () {
        Route::post('domains/bulk', [P::class, 'bulk'])->name('bulk');
        Route::put('domains/{domain}/nameservers', [P::class, 'nameservers'])->name('nameservers');
        Route::put('domains/{domain}/lock', [P::class, 'lock'])->name('lock');
        Route::put('domains/{domain}/privacy', [P::class, 'privacy'])->name('privacy');
        Route::put('domains/{domain}/dnssec', [P::class, 'dnssec'])->name('dnssec');
        Route::put('domains/{domain}/auto-renew', [P::class, 'autoRenew'])->name('auto_renew');
        Route::post('domains/{domain}/transfer-out', [P::class, 'transferOut'])->middleware('throttle:6,1')->name('transfer_out');
        Route::delete('domains/{domain}/transfer', [P::class, 'cancelTransfer'])->name('transfer_cancel');
        Route::put('domains/{domain}/contacts', [P::class, 'updateContact'])->name('contacts.update');
    });
});

Route::prefix('staff/domains')->as('staff.domains.')->middleware(['auth:sanctum', 'actor:staff', 'staff.ip', 'staff.mfa', 'staff.activity'])->group(function () {
    Route::middleware('permission:services.view')->group(function () {
        Route::get('overview', [A::class, 'overview'])->name('overview');
        Route::get('registrars', [A::class, 'registrars'])->name('registrars');
        Route::get('tlds', [A::class, 'tlds'])->name('tlds');
        Route::get('domains', [A::class, 'domains'])->name('domains');
        Route::get('domains/{domain}', [A::class, 'domain'])->name('domains.show');
        Route::get('operations', [A::class, 'operations'])->name('operations');
        Route::get('operations/{operation}', [A::class, 'operationShow'])->name('operations.show');
        Route::get('webhook-events', [A::class, 'webhookEvents'])->name('webhooks');
    });
    Route::middleware('permission:providers.manage')->group(function () {
        Route::post('registrars', [A::class, 'storeRegistrar'])->name('registrars.store');
        Route::patch('registrars/{account}', [A::class, 'updateRegistrar'])->name('registrars.update');
        Route::post('registrars/{account}/verify', [A::class, 'verifyRegistrar'])->middleware('throttle:20,1')->name('registrars.verify');
        Route::post('registrars/{account}/webhook-secret', [A::class, 'rotateWebhook'])->middleware('throttle:6,1')->name('registrars.webhook');
    });
    Route::middleware('permission:domains.manage')->group(function () {
        Route::patch('tlds/{tld}', [A::class, 'updateTld'])->name('tlds.update');
        Route::post('domains/{domain}/adopt', [A::class, 'adopt'])->middleware('throttle:20,1')->name('domains.adopt');
        Route::post('domains/{domain}/actions/{action}', [A::class, 'action'])->where('action', '[a-z-]{3,20}')->middleware('throttle:30,1')->name('domains.action');
        Route::post('operations/{operation}/retry', [A::class, 'retry'])->name('operations.retry');
        Route::post('operations/{operation}/recheck', [A::class, 'recheck'])->name('operations.recheck');
        Route::post('operations/{operation}/abandon', [A::class, 'abandon'])->name('operations.abandon');
        Route::post('operations/{operation}/apply-contact', [A::class, 'applyContact'])->name('operations.apply_contact');
    });
});

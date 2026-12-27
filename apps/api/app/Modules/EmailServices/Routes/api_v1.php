<?php

declare(strict_types=1);

use App\Modules\EmailServices\Http\Controllers\Admin\EmailAdminController as A;
use App\Modules\EmailServices\Http\Controllers\PortalEmailController as P;
use App\Modules\EmailServices\Http\Controllers\TransactionalWebhookController;
use Illuminate\Support\Facades\Route;

// Transactional delivery events (a monitoring hint; never activates or pays for anything).
Route::post('webhooks/email/{account}/{secret}', TransactionalWebhookController::class)->middleware('throttle:300,1')->name('email.webhook');

/*
 * Business email for customers (Phase 12). Reads need services.view, changes need services.manage. Every change at the mail platform is a
 * queued operation, answered with 202.
 */
Route::middleware(['auth:sanctum', 'actor:customer', 'org.member'])->prefix('organizations/{organization}/email')->as('portal.email.')->group(function () {
    Route::get('services', [P::class, 'services'])->name('services');
    Route::get('domains/{domain}', [P::class, 'domain'])->name('domain');
    Route::get('domains/{domain}/operations', [P::class, 'operations'])->name('operations');
    Route::get('domains/{domain}/quarantine', [P::class, 'quarantine'])->middleware('throttle:30,1')->name('quarantine');
    Route::get('mailboxes/{mailbox}', [P::class, 'mailbox'])->name('mailbox');
    Route::middleware(['throttle:30,1', 'idempotent'])->group(function () {
        Route::post('services/{service}/domains', [P::class, 'addDomain'])->name('domains.add');
        Route::post('domains/{domain}/check', [P::class, 'check'])->middleware('throttle:12,1,mailcheck')->name('domains.check');
        Route::post('domains/{domain}/dns/publish', [P::class, 'publishDns'])->name('domains.publish');
        Route::post('domains/{domain}/dns/restore-mx', [P::class, 'restoreMx'])->name('domains.restore_mx');
        Route::put('domains/{domain}/mx-mode', [P::class, 'mxMode'])->name('domains.mx_mode');
        Route::put('domains/{domain}/dmarc', [P::class, 'dmarc'])->name('domains.dmarc');
        Route::put('domains/{domain}/spam', [P::class, 'spam'])->name('domains.spam');
        Route::delete('domains/{domain}', [P::class, 'deleteDomain'])->name('domains.delete');
        Route::post('domains/{domain}/mailboxes', [P::class, 'createMailbox'])->name('mailboxes.create');
        Route::put('mailboxes/{mailbox}/password', [P::class, 'password'])->middleware('throttle:10,1,mailpw')->name('mailboxes.password');
        Route::put('mailboxes/{mailbox}/quota', [P::class, 'quota'])->name('mailboxes.quota');
        Route::post('mailboxes/{mailbox}/suspend', [P::class, 'suspend'])->name('mailboxes.suspend');
        Route::post('mailboxes/{mailbox}/unsuspend', [P::class, 'unsuspend'])->name('mailboxes.unsuspend');
        Route::post('mailboxes/{mailbox}/delete', [P::class, 'deleteMailbox'])->name('mailboxes.delete');
        Route::post('mailboxes/{mailbox}/migrations', [P::class, 'startMigration'])->middleware('throttle:6,1,mailmig')->name('migrations.start');
        Route::delete('mailboxes/{mailbox}/migrations/{migration}', [P::class, 'removeMigration'])->name('migrations.remove');
    });
});

Route::prefix('staff/email')->as('staff.email.')->middleware(['auth:sanctum', 'actor:staff', 'staff.ip', 'staff.mfa', 'staff.activity'])->group(function () {
    Route::middleware('permission:services.view')->group(function () {
        Route::get('overview', [A::class, 'overview'])->name('overview');
        Route::get('mailbox-accounts', [A::class, 'mailboxAccounts'])->name('mailbox_accounts');
        Route::get('transactional-accounts', [A::class, 'transactionalAccounts'])->name('transactional_accounts');
        Route::get('transactional-accounts/{account}/sending-domains', [A::class, 'sendingDomains'])->name('sending_domains');
        Route::get('messages', [A::class, 'messages'])->name('messages');
        Route::get('events', [A::class, 'events'])->name('events');
        Route::get('suppressions', [A::class, 'suppressions'])->name('suppressions');
        Route::get('packages', [A::class, 'packages'])->name('packages');
        Route::get('domains', [A::class, 'domains'])->name('domains');
        Route::get('domains/{domain}', [A::class, 'domain'])->name('domains.show');
        Route::get('mailboxes', [A::class, 'mailboxes'])->name('mailboxes');
        Route::get('operations', [A::class, 'operations'])->name('operations');
        Route::get('operations/{operation}', [A::class, 'operationShow'])->name('operations.show');
    });
    Route::middleware('permission:providers.manage')->group(function () {
        Route::post('mailbox-accounts', [A::class, 'storeMailboxAccount'])->name('mailbox_accounts.store');
        Route::patch('mailbox-accounts/{account}', [A::class, 'updateMailboxAccount'])->name('mailbox_accounts.update');
        Route::post('mailbox-accounts/{account}/verify', [A::class, 'verifyMailboxAccount'])->middleware('throttle:20,1')->name('mailbox_accounts.verify');
        Route::post('transactional-accounts', [A::class, 'storeTransactionalAccount'])->name('transactional_accounts.store');
        Route::patch('transactional-accounts/{account}', [A::class, 'updateTransactionalAccount'])->name('transactional_accounts.update');
        Route::post('transactional-accounts/{account}/verify', [A::class, 'verifyTransactionalAccount'])->middleware('throttle:20,1')->name('transactional_accounts.verify');
        Route::post('transactional-accounts/{account}/test-send', [A::class, 'testSend'])->middleware('throttle:6,1')->name('transactional_accounts.test');
        Route::post('transactional-accounts/{account}/webhook-secret', [A::class, 'rotateWebhook'])->middleware('throttle:6,1')->name('transactional_accounts.webhook');
        Route::post('transactional-accounts/{account}/sending-domains', [A::class, 'addSendingDomain'])->middleware('throttle:20,1')->name('sending_domains.store');
        Route::post('transactional-accounts/{account}/sending-domains/{domain}/verify', [A::class, 'verifySendingDomain'])->middleware('throttle:20,1')->name('sending_domains.verify');
        Route::post('packages', [A::class, 'storePackage'])->name('packages.store');
        Route::patch('packages/{package}', [A::class, 'updatePackage'])->name('packages.update');
        Route::post('suppressions', [A::class, 'addSuppression'])->name('suppressions.store');
        Route::delete('suppressions/{suppression}', [A::class, 'removeSuppression'])->name('suppressions.destroy');
        Route::post('services/{service}/attach', [A::class, 'attachService'])->name('services.attach');
    });
    Route::middleware('permission:domains.manage')->group(function () {
        Route::post('sync', [A::class, 'sync'])->middleware('throttle:4,1')->name('sync');
        Route::post('domains/{domain}/actions/{action}', [A::class, 'domainAction'])->where('action', '[a-z]{3,12}')->middleware('throttle:30,1')->name('domains.action');
        Route::post('mailboxes/{mailbox}/actions/{action}', [A::class, 'mailboxAction'])->where('action', '[a-z]{3,12}')->middleware('throttle:30,1')->name('mailboxes.action');
        Route::post('operations/{operation}/retry', [A::class, 'retry'])->name('operations.retry');
        Route::post('operations/{operation}/recheck', [A::class, 'recheck'])->name('operations.recheck');
        Route::post('operations/{operation}/abandon', [A::class, 'abandon'])->name('operations.abandon');
    });
});

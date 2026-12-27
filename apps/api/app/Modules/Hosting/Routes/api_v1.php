<?php

declare(strict_types=1);

use App\Modules\Hosting\Http\Controllers\Admin\HostingAdminController as A;
use App\Modules\Hosting\Http\Controllers\HostingWebhookController;
use App\Modules\Hosting\Http\Controllers\PortalHostingController as P;
use Illuminate\Support\Facades\Route;

/*
 * Hosting control panels (Phase 09): the customer hosting dashboard, the staff hosting console and the
 * signed webhook endpoint for panel hook scripts.
 */
Route::post('hosting/webhooks/{server}', HostingWebhookController::class)->middleware('throttle:120,1')->name('hosting.webhook');

Route::middleware(['auth:sanctum', 'actor:customer', 'org.member'])->prefix('organizations/{organization}/hosting')->as('portal.hosting.')->group(function () {
    Route::get('/', [P::class, 'index'])->name('index');
    Route::get('{account}', [P::class, 'show'])->name('show');
    Route::get('{account}/operations', [P::class, 'operations'])->name('operations');
    Route::post('{account}/refresh', [P::class, 'refresh'])->middleware('throttle:6,1')->name('refresh');
    Route::middleware('throttle:60,1')->group(function () {
        Route::get('{account}/databases', [P::class, 'databases'])->name('databases');
        Route::get('{account}/ftp', [P::class, 'ftp'])->name('ftp');
        Route::get('{account}/dns', [P::class, 'dns'])->name('dns');
        Route::get('{account}/backups', [P::class, 'backups'])->name('backups');
        Route::get('{account}/sub-accounts', [P::class, 'subAccounts'])->name('sub_accounts');
    });
    Route::middleware(['throttle:30,1', 'idempotent'])->group(function () {
        Route::post('{account}/databases', [P::class, 'createDatabase'])->name('databases.store');
        Route::delete('{account}/databases/{name}', [P::class, 'deleteDatabase'])->where('name', '[a-z0-9_]{1,64}')->name('databases.delete');
        Route::post('{account}/ftp', [P::class, 'createFtp'])->name('ftp.store');
        Route::delete('{account}/ftp/{login}', [P::class, 'deleteFtp'])->where('login', '[A-Za-z0-9._@-]{1,100}')->name('ftp.delete');
        Route::post('{account}/dns', [P::class, 'addDns'])->name('dns.store');
        Route::post('{account}/dns/delete', [P::class, 'deleteDns'])->name('dns.delete');
        Route::post('{account}/ssl', [P::class, 'installSsl'])->name('ssl.install');
        Route::post('{account}/ssl/auto', [P::class, 'autoSsl'])->name('ssl.auto');
        Route::post('{account}/backups', [P::class, 'createBackup'])->name('backups.store');
        Route::post('{account}/password', [P::class, 'password'])->name('password');
        Route::post('{account}/sub-accounts', [P::class, 'createSubAccount'])->name('sub_accounts.store');
        Route::post('{account}/sub-accounts/{sub}/{action}', [P::class, 'subAccountAction'])->where('action', 'suspend|unsuspend|terminate')->name('sub_accounts.action');
    });
    Route::post('{account}/sso', [P::class, 'sso'])->middleware('throttle:10,1')->name('sso');
});

Route::prefix('staff/hosting')->as('staff.hosting.')->middleware(['auth:sanctum', 'actor:staff', 'staff.ip', 'staff.mfa', 'staff.activity'])->group(function () {
    Route::middleware('permission:services.view')->group(function () {
        Route::get('servers', [A::class, 'servers'])->name('servers');
        Route::get('packages', [A::class, 'packages'])->name('packages');
        Route::get('accounts', [A::class, 'accounts'])->name('accounts');
        Route::get('accounts/{account}', [A::class, 'account'])->name('accounts.show');
        Route::get('operations', [A::class, 'operations'])->name('operations');
        Route::get('operations/{operation}', [A::class, 'operation'])->name('operations.show');
        Route::get('migrations', [A::class, 'migrations'])->name('migrations');
        Route::get('webhook-events', [A::class, 'webhookEvents'])->name('webhooks');
    });
    Route::middleware('permission:hosting.manage')->group(function () {
        Route::post('servers', [A::class, 'storeServer'])->name('servers.store');
        Route::patch('servers/{server}', [A::class, 'updateServer'])->name('servers.update');
        Route::post('servers/{server}/test', [A::class, 'testServer'])->middleware('throttle:20,1')->name('servers.test');
        Route::post('servers/{server}/status', [A::class, 'serverStatus'])->name('servers.status');
        Route::get('servers/{server}/webhook', [A::class, 'webhookSecret'])->name('servers.webhook');
        Route::post('servers/{server}/webhook', [A::class, 'webhookSecret'])->name('servers.webhook.rotate');
        Route::post('packages', [A::class, 'storePackage'])->name('packages.store');
        Route::patch('packages/{package}', [A::class, 'storePackage'])->name('packages.update');
        Route::post('accounts/link', [A::class, 'link'])->name('accounts.link');
        Route::post('accounts/{account}/migrate', [A::class, 'migrate'])->name('accounts.migrate');
        Route::post('migrations/{migration}/{step}', [A::class, 'migrationStep'])->where('step', 'copy_data|switch|remove_source')->name('migrations.step');
    });
    Route::middleware('permission:services.manage')->group(function () {
        Route::post('accounts/{account}/{action}', [A::class, 'accountAction'])->where('action', 'suspend|unsuspend|terminate|sync|change_package|set_limits')->name('accounts.action');
        Route::post('operations/{operation}/retry', [A::class, 'retryOperation'])->name('operations.retry');
        Route::post('operations/{operation}/cancel', [A::class, 'cancelOperation'])->name('operations.cancel');
    });
});

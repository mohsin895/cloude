<?php

declare(strict_types=1);

use App\Modules\Compute\Http\Controllers\Admin\ComputeAdminController as A;
use App\Modules\Compute\Http\Controllers\AgentReportController;
use App\Modules\Compute\Http\Controllers\PortalComputeController as P;
use Illuminate\Support\Facades\Route;

/*
 * VPS, VDS, GPU and dedicated servers (Phase 10): the customer server dashboard, the staff compute
 * console, and the resource-report endpoint for the optional monitoring agent.
 */
Route::get('compute/plans/{plan}/options', [P::class, 'planOptionsPublic'])->middleware('throttle:60,1')->name('compute.plan_options');
Route::post('agent/report', AgentReportController::class)->middleware('throttle:30,1')->name('compute.agent.report');

Route::middleware(['auth:sanctum', 'actor:customer', 'org.member'])->prefix('organizations/{organization}')->as('portal.compute.')->group(function () {
    Route::get('compute/options', [P::class, 'options'])->name('options');
    Route::get('ssh-keys', [P::class, 'sshKeys'])->name('ssh_keys');
    Route::middleware('throttle:30,1')->group(function () {
        Route::post('ssh-keys', [P::class, 'addSshKey'])->name('ssh_keys.store');
        Route::delete('ssh-keys/{key}', [P::class, 'deleteSshKey'])->name('ssh_keys.delete');
    });

    Route::prefix('servers')->group(function () {
        Route::get('/', [P::class, 'index'])->name('index');
        Route::get('{server}', [P::class, 'show'])->name('show');
        Route::get('{server}/operations', [P::class, 'operations'])->name('operations');
        Route::get('{server}/events', [P::class, 'events'])->name('events');
        Route::get('{server}/snapshots', [P::class, 'snapshots'])->name('snapshots');
        Route::get('{server}/backups', [P::class, 'backups'])->name('backups');
        Route::get('{server}/firewall', [P::class, 'firewall'])->name('firewall');
        Route::get('{server}/images', [P::class, 'reinstallImages'])->name('reinstall_images');
        Route::middleware('throttle:60,1')->group(function () {
            Route::get('{server}/metrics', [P::class, 'metrics'])->name('metrics');
            Route::get('{server}/bandwidth', [P::class, 'bandwidth'])->name('bandwidth');
        });
        Route::middleware(['throttle:20,1', 'idempotent'])->group(function () {
            Route::post('{server}/actions/{action}', [P::class, 'action'])->where('action', '[a-z_]{3,20}')->name('action');
            Route::post('{server}/reinstall', [P::class, 'reinstall'])->name('reinstall');
            Route::post('{server}/{kind}', [P::class, 'createImage'])->where('kind', 'snapshots|backups')->name('image.store');
            Route::post('{server}/{kind}/{image}/{do}', [P::class, 'imageAction'])->where('kind', 'snapshots|backups')->where('do', 'delete|restore')->name('image.action');
            Route::put('{server}/firewall', [P::class, 'setFirewall'])->name('firewall.update');
            Route::put('{server}/rdns', [P::class, 'setRdns'])->name('rdns');
        });
        Route::middleware('throttle:6,1')->group(function () {
            Route::post('{server}/console', [P::class, 'console'])->name('console');
            Route::post('{server}/root-password', [P::class, 'rootPassword'])->name('password');
            Route::post('{server}/agent', [P::class, 'agentToken'])->name('agent.issue');
            Route::delete('{server}/agent', [P::class, 'agentToken'])->name('agent.revoke');
        });
    });
});

Route::prefix('staff/compute')->as('staff.compute.')->middleware(['auth:sanctum', 'actor:staff', 'staff.ip', 'staff.mfa', 'staff.activity'])->group(function () {
    Route::middleware('permission:services.view')->group(function () {
        Route::get('matrix', [A::class, 'matrix'])->name('matrix');
        Route::get('accounts', [A::class, 'accounts'])->name('accounts');
        Route::get('os-templates', [A::class, 'osTemplates'])->name('os_templates');
        Route::get('profiles', [A::class, 'profiles'])->name('profiles');
        Route::get('servers', [A::class, 'servers'])->name('servers');
        Route::get('servers/{server}', [A::class, 'server'])->name('servers.show');
        Route::get('operations', [A::class, 'operations'])->name('operations');
        Route::get('operations/{operation}', [A::class, 'operation'])->name('operations.show');
        Route::get('gpu/models', [A::class, 'gpuModels'])->name('gpu.models');
        Route::get('gpu/devices', [A::class, 'gpuDevices'])->name('gpu.devices');
        Route::get('gpu/inventory', [A::class, 'gpuInventory'])->name('gpu.inventory');
    });
    Route::middleware('permission:compute.manage')->group(function () {
        Route::post('accounts', [A::class, 'storeAccount'])->name('accounts.store');
        Route::patch('accounts/{account}', [A::class, 'updateAccount'])->name('accounts.update');
        Route::post('accounts/{account}/verify', [A::class, 'verifyAccount'])->middleware('throttle:20,1')->name('accounts.verify');
        Route::post('accounts/{account}/sync-images', [A::class, 'syncImages'])->middleware('throttle:10,1')->name('accounts.images');
        Route::get('accounts/{account}/products', [A::class, 'products'])->middleware('throttle:20,1')->name('accounts.products');
        Route::post('accounts/{account}/orders', [A::class, 'order'])->middleware('throttle:10,1')->name('accounts.order');
        Route::patch('os-templates/{template}', [A::class, 'updateOsTemplate'])->name('os_templates.update');
        Route::post('profiles', [A::class, 'saveProfile'])->name('profiles.store');
        Route::patch('profiles/{profile}', [A::class, 'saveProfile'])->name('profiles.update');
        Route::post('servers/link', [A::class, 'link'])->name('servers.link');
        Route::post('servers/{server}/sync', [A::class, 'sync'])->middleware('throttle:20,1')->name('servers.sync');
        Route::post('servers/{server}/actions/{action}', [A::class, 'action'])->where('action', '[a-z_]{3,20}')->middleware(['throttle:30,1', 'idempotent'])->name('servers.action');
        Route::post('operations/{operation}/retry', [A::class, 'retry'])->name('operations.retry');
        Route::post('operations/{operation}/cancel', [A::class, 'cancel'])->name('operations.cancel');
        Route::post('gpu/models', [A::class, 'saveGpuModel'])->name('gpu.models.store');
        Route::post('gpu/devices', [A::class, 'addGpuDevice'])->name('gpu.devices.store');
        Route::patch('gpu/devices/{device}', [A::class, 'updateGpuDevice'])->name('gpu.devices.update');
    });
});

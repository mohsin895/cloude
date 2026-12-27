<?php

declare(strict_types=1);

use App\Modules\Status\Http\Controllers\Admin\StatusAdminController;
use App\Modules\Status\Http\Controllers\PublicStatusController;
use Illuminate\Support\Facades\Route;

Route::prefix('public/status')->as('public.status.')->controller(PublicStatusController::class)->group(function () {
    Route::get('/', 'summary')->middleware('throttle:120,1')->name('summary');
    Route::get('history', 'history')->middleware('throttle:60,1')->name('history');
    Route::get('incidents/{incident}', 'incident')->middleware('throttle:60,1')->name('incident');
    Route::post('subscribers', 'subscribe')->middleware(['site.key', 'throttle:public-forms'])->name('subscribe');
    Route::post('subscribers/confirm/{token}', 'confirm')->middleware(['site.key', 'throttle:20,1'])->where('token', '[A-Za-z0-9]{20,80}')->name('confirm');
    Route::post('subscribers/unsubscribe/{token}', 'unsubscribe')->middleware(['site.key', 'throttle:20,1'])->name('unsubscribe');
});

Route::prefix('staff/status')->as('staff.status.')->middleware(['auth:sanctum', 'actor:staff', 'staff.ip', 'staff.mfa', 'staff.activity', 'permission:status.manage'])->group(function () {
    Route::get('/', [StatusAdminController::class, 'index'])->name('index');
    Route::post('components', [StatusAdminController::class, 'saveComponent'])->name('components.create');
    Route::put('components/{component}', [StatusAdminController::class, 'saveComponent'])->name('components.update');
    Route::post('incidents', [StatusAdminController::class, 'create'])->name('incidents.create');
    Route::post('incidents/{incident}/updates', [StatusAdminController::class, 'update'])->name('incidents.update');
});

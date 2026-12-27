<?php

declare(strict_types=1);

use App\Modules\Notifications\Http\Controllers\Admin\NotificationAdminController;
use App\Modules\Notifications\Http\Controllers\PreferencesController;
use App\Modules\Notifications\Http\Controllers\WhatsAppWebhookController;
use Illuminate\Support\Facades\Route;

// Meta calls these; the POST verifies X-Hub-Signature-256 itself.
Route::get('webhooks/whatsapp', [WhatsAppWebhookController::class, 'verify'])->middleware('throttle:60,1')->name('webhooks.whatsapp.verify');
Route::post('webhooks/whatsapp', [WhatsAppWebhookController::class, 'receive'])->middleware('throttle:600,1')->name('webhooks.whatsapp.receive');

Route::middleware(['auth:sanctum', 'actor:customer', 'abilities:session'])->prefix('auth')->as('auth.')->group(function () {
    Route::get('notification-preferences', [PreferencesController::class, 'show'])->name('notification-preferences');
    Route::put('notification-preferences', [PreferencesController::class, 'update'])->middleware('throttle:30,1')->name('notification-preferences.update');
    Route::post('push-devices', [PreferencesController::class, 'registerDevice'])->middleware('throttle:20,1')->name('push-devices.register');
    Route::delete('push-devices/{device}', [PreferencesController::class, 'removeDevice'])->name('push-devices.remove');
    Route::post('whatsapp', [PreferencesController::class, 'whatsappOptIn'])->middleware('throttle:10,1')->name('whatsapp.opt-in');
    Route::delete('whatsapp', [PreferencesController::class, 'whatsappOptOut'])->name('whatsapp.opt-out');
});

Route::prefix('staff/notifications')->as('staff.notifications.')->middleware(['auth:sanctum', 'actor:staff', 'staff.ip', 'staff.mfa', 'staff.activity', 'permission:notifications.manage'])->group(function () {
    Route::get('channels', [NotificationAdminController::class, 'channels'])->name('channels');
    Route::get('deliveries', [NotificationAdminController::class, 'deliveries'])->name('deliveries');
    Route::get('templates', [NotificationAdminController::class, 'templates'])->name('templates');
    Route::put('templates/{topic}/{channel}', [NotificationAdminController::class, 'saveTemplate'])->where('topic', '[a-z_.]+')->whereIn('channel', ['email', 'in_app', 'sms', 'push', 'whatsapp'])->name('templates.save');
});

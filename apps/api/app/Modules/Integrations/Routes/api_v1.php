<?php

declare(strict_types=1);

use App\Modules\Integrations\Http\Controllers\Admin\DeveloperAdminController;
use App\Modules\Integrations\Http\Controllers\Admin\IntegrationAdminController;
use App\Modules\Integrations\Http\Controllers\Admin\WebhookAdminController;
use App\Modules\Integrations\Http\Controllers\Developer\DeveloperController;
use App\Modules\Integrations\Http\Controllers\Developer\OAuthController;
use App\Modules\Integrations\Http\Controllers\Developer\SandboxController;
use App\Modules\Integrations\Http\Controllers\InboundWebhookController;
use Illuminate\Support\Facades\Route;

// Public, throttled receiver: authenticated by an unguessable per-connection token and, optionally, an HMAC signature.
Route::post('integrations/inbound/{token}', InboundWebhookController::class)->middleware('throttle:120,1')->where('token', '[A-Za-z0-9]{20,80}')->name('integrations.inbound');

// OAuth endpoints an application calls (client authentication happens inside).
Route::post('oauth/token', [OAuthController::class, 'token'])->middleware('throttle:60,1')->name('oauth.token');
Route::post('oauth/revoke', [OAuthController::class, 'revoke'])->middleware('throttle:60,1')->name('oauth.revoke');

// Developer portal. Reading needs api_tokens.manage; changes need an interactive session (checked in the controller).
Route::middleware(['auth:sanctum', 'actor:customer', 'org.member'])->prefix('organizations/{organization}/developer')->as('developer.')->group(function () {
    Route::get('catalog', [DeveloperController::class, 'catalog'])->name('catalog');
    Route::get('overview', [DeveloperController::class, 'overview'])->name('overview');
    Route::get('usage', [DeveloperController::class, 'usage'])->name('usage');
    Route::get('logs', [DeveloperController::class, 'logs'])->name('logs');

    Route::get('oauth/clients', [DeveloperController::class, 'clients'])->name('clients.index');
    Route::post('oauth/clients', [DeveloperController::class, 'clientStore'])->middleware('throttle:20,1')->name('clients.store');
    Route::delete('oauth/clients/{client}', [DeveloperController::class, 'clientRevoke'])->name('clients.revoke');
    Route::get('oauth/authorize/{clientId}', [DeveloperController::class, 'authorizeInfo'])->name('oauth.info');
    Route::post('oauth/authorize', [DeveloperController::class, 'authorizeApprove'])->middleware('throttle:30,1')->name('oauth.approve');

    Route::get('webhooks', [DeveloperController::class, 'endpoints'])->name('webhooks.index');
    Route::post('webhooks', [DeveloperController::class, 'endpointStore'])->name('webhooks.store');
    Route::patch('webhooks/{endpoint}', [DeveloperController::class, 'endpointUpdate'])->name('webhooks.update');
    Route::delete('webhooks/{endpoint}', [DeveloperController::class, 'endpointDestroy'])->name('webhooks.destroy');
    Route::post('webhooks/{endpoint}/rotate-secret', [DeveloperController::class, 'endpointRotate'])->name('webhooks.rotate');
    Route::post('webhooks/{endpoint}/test', [DeveloperController::class, 'endpointTest'])->middleware('throttle:20,1')->name('webhooks.test');
    Route::get('webhooks/{endpoint}/deliveries', [DeveloperController::class, 'deliveries'])->name('webhooks.deliveries');
    Route::post('webhook-deliveries/{delivery}/retry', [DeveloperController::class, 'deliveryRetry'])->name('webhooks.deliveries.retry');
});

// Sandbox: sample data only, reachable only with a sandbox key (enforced by the API-key guard).
Route::middleware(['auth:sanctum', 'actor:customer', 'org.member'])->prefix('sandbox/organizations/{organization}')->as('sandbox.')->group(function () {
    Route::get('dashboard', [SandboxController::class, 'dashboard'])->name('dashboard');
    Route::get('services', [SandboxController::class, 'services'])->name('services');
    Route::get('services/{service}', [SandboxController::class, 'service'])->name('service');
    Route::get('billing/invoices', [SandboxController::class, 'invoices'])->name('invoices');
    Route::get('billing/invoices/{invoice}', [SandboxController::class, 'invoice'])->name('invoice');
    Route::get('domains', [SandboxController::class, 'domains'])->name('domains');
    Route::post('orders', [SandboxController::class, 'order'])->name('order');
});

$staff = ['auth:sanctum', 'actor:staff', 'staff.ip', 'staff.mfa', 'staff.activity'];

Route::prefix('staff/integrations')->as('staff.integrations.')->middleware($staff)->group(function () {
    Route::middleware('permission:integrations.view')->group(function () {
        Route::get('overview', [IntegrationAdminController::class, 'overview'])->name('overview');
        Route::get('providers', [IntegrationAdminController::class, 'directory'])->name('providers.index');
        Route::get('providers/{slug}', [IntegrationAdminController::class, 'provider_'])->name('providers.show');
        Route::get('connections', [IntegrationAdminController::class, 'connectionIndex'])->name('connections.index');
        Route::get('connections/{id}', [IntegrationAdminController::class, 'connectionShow'])->name('connections.show');
        Route::get('logs', [IntegrationAdminController::class, 'logs'])->name('logs');
        Route::get('alerts', [IntegrationAdminController::class, 'alerts'])->name('alerts');
        Route::get('webhooks/events', [WebhookAdminController::class, 'events'])->name('webhooks.events');
        Route::get('webhooks/endpoints', [WebhookAdminController::class, 'endpoints'])->name('webhooks.endpoints');
        Route::get('webhooks/queue', [WebhookAdminController::class, 'queue'])->name('webhooks.queue');
        Route::get('webhooks/inbound', [WebhookAdminController::class, 'inbound'])->name('webhooks.inbound');
    });

    Route::middleware('permission:integrations.manage')->group(function () {
        Route::post('providers', [IntegrationAdminController::class, 'createProvider'])->name('providers.store');
        Route::patch('providers/{slug}', [IntegrationAdminController::class, 'updateProvider'])->name('providers.update');
        Route::post('connections', [IntegrationAdminController::class, 'connectionStore'])->name('connections.store');
        Route::patch('connections/{id}', [IntegrationAdminController::class, 'connectionUpdate'])->name('connections.update');
        Route::delete('connections/{id}', [IntegrationAdminController::class, 'connectionDestroy'])->name('connections.destroy');
        Route::post('connections/{id}/test', [IntegrationAdminController::class, 'connectionTest'])->middleware('throttle:20,1')->name('connections.test');
        Route::post('connections/{id}/enable', [IntegrationAdminController::class, 'connectionEnable'])->name('connections.enable');
        Route::post('connections/{id}/disable', [IntegrationAdminController::class, 'connectionDisable'])->name('connections.disable');
        Route::post('connections/{id}/inbound-secret', [IntegrationAdminController::class, 'rotateInboundSecret'])->name('connections.inbound-secret');
        Route::post('alerts/{id}/acknowledge', [IntegrationAdminController::class, 'acknowledgeAlert'])->name('alerts.ack');
        Route::post('alerts/{id}/resolve', [IntegrationAdminController::class, 'resolveAlert'])->name('alerts.resolve');

        Route::post('webhooks/endpoints', [WebhookAdminController::class, 'store'])->name('webhooks.endpoints.store');
        Route::patch('webhooks/endpoints/{id}', [WebhookAdminController::class, 'update'])->name('webhooks.endpoints.update');
        Route::delete('webhooks/endpoints/{id}', [WebhookAdminController::class, 'destroy'])->name('webhooks.endpoints.destroy');
        Route::post('webhooks/endpoints/{id}/rotate-secret', [WebhookAdminController::class, 'rotate'])->name('webhooks.endpoints.rotate');
        Route::post('webhooks/endpoints/{id}/test', [WebhookAdminController::class, 'test'])->middleware('throttle:20,1')->name('webhooks.endpoints.test');
        Route::post('webhooks/deliveries/{id}/retry', [WebhookAdminController::class, 'retry'])->name('webhooks.deliveries.retry');
        Route::post('webhooks/deliveries/{id}/abandon', [WebhookAdminController::class, 'abandon'])->name('webhooks.deliveries.abandon');
    });

    // Staff view of API usage across all organisations.
    Route::get('developer/usage', [DeveloperAdminController::class, 'usage'])->middleware('permission:developer.view')->name('developer.usage');
});

<?php

declare(strict_types=1);

use App\Modules\Ai\Http\Controllers\Admin\AiConfigController;
use App\Modules\Ai\Http\Controllers\Admin\AiStaffController;
use App\Modules\Ai\Http\Controllers\AssistantController;
use Illuminate\Support\Facades\Route;

// Customer assistant. The organisation comes from the URL and is checked against the signed-in member; every tool is scoped to it.
Route::middleware(['auth:sanctum', 'actor:customer', 'org.member'])->prefix('organizations/{organization}/ai')->as('portal.ai.')->group(function () {
    Route::get('status', [AssistantController::class, 'status'])->name('status');
    Route::post('chat', [AssistantController::class, 'chat'])->middleware('throttle:20,1')->name('chat');
    Route::get('conversations/{conversation}', [AssistantController::class, 'conversation'])->name('conversation');
    Route::post('proposals/{proposal}/confirm', [AssistantController::class, 'confirm'])->middleware('throttle:20,1')->name('proposal.confirm');
    Route::post('proposals/{proposal}/reject', [AssistantController::class, 'reject'])->name('proposal.reject');
    Route::post('messages/{message}/feedback', [AssistantController::class, 'feedback'])->middleware('throttle:30,1')->name('feedback');
});

$staff = ['auth:sanctum', 'actor:staff', 'staff.ip', 'staff.mfa', 'staff.activity'];

Route::prefix('staff/ai')->as('staff.ai.')->middleware($staff)->group(function () {
    Route::middleware('permission:ai.use')->group(function () {
        Route::get('status', [AiStaffController::class, 'status'])->name('status');
        Route::post('chat', [AiStaffController::class, 'chat'])->middleware('throttle:30,1')->name('chat');
        Route::get('conversations/{conversation}', [AiStaffController::class, 'conversation'])->name('conversation');
        Route::get('insights', [AiStaffController::class, 'insightHistory'])->name('insights.history');
        Route::post('insights', [AiStaffController::class, 'insight'])->middleware('throttle:10,1')->name('insights');
        Route::post('tickets/{ticket}/classify', [AiStaffController::class, 'classify'])->middleware('throttle:20,1')->name('classify');
        Route::post('explain-log', [AiStaffController::class, 'explainLog'])->middleware('throttle:10,1')->name('explain-log');
        Route::get('servers/{server}/anomalies', [AiStaffController::class, 'anomalies'])->middleware('permission:services.view')->name('anomalies');
        Route::get('servers/{server}/forecast', [AiStaffController::class, 'forecast'])->middleware('permission:services.view')->name('forecast');
    });
    // Deciding on a proposal needs the dedicated approval permission; the executor re-checks the action's own permission.
    Route::middleware('permission:ai.tools.approve')->group(function () {
        Route::get('proposals', [AiStaffController::class, 'proposals'])->name('proposals');
        Route::post('proposals/{proposal}/approve', [AiStaffController::class, 'approve'])->middleware('throttle:20,1')->name('proposals.approve');
        Route::post('proposals/{proposal}/reject', [AiStaffController::class, 'reject'])->name('proposals.reject');
    });
    Route::middleware('permission:ai.view')->group(function () {
        Route::get('usage', [AiConfigController::class, 'usage'])->name('usage');
        Route::get('tool-calls', [AiConfigController::class, 'toolCalls'])->name('tool-calls');
    });
    Route::middleware('permission:ai.manage')->group(function () {
        Route::get('config', [AiConfigController::class, 'show'])->name('config');
        Route::post('providers', [AiConfigController::class, 'saveProvider'])->name('providers.create');
        Route::put('providers/{provider}', [AiConfigController::class, 'saveProvider'])->name('providers.update');
        Route::post('providers/{provider}/test', [AiConfigController::class, 'testProvider'])->middleware('throttle:6,1')->name('providers.test');
        Route::post('providers/{provider}/enable', [AiConfigController::class, 'enableProvider'])->name('providers.enable');
        Route::post('models', [AiConfigController::class, 'saveModel'])->name('models.create');
        Route::put('models/{model}', [AiConfigController::class, 'saveModel'])->name('models.update');
        Route::put('assignments/{audience}', [AiConfigController::class, 'assign'])->name('assign');
        Route::get('prompts/{key}', [AiConfigController::class, 'prompts'])->where('key', '[a-z.]+')->name('prompts');
        Route::post('prompts/{key}', [AiConfigController::class, 'addPrompt'])->where('key', '[a-z.]+')->name('prompts.add');
        Route::post('prompt-versions/{prompt}/activate', [AiConfigController::class, 'activatePrompt'])->name('prompts.activate');
        Route::put('limits', [AiConfigController::class, 'saveLimit'])->name('limits.save');
        Route::delete('limits/{limit}', [AiConfigController::class, 'deleteLimit'])->name('limits.delete');
        Route::put('policies/{action}', [AiConfigController::class, 'savePolicy'])->where('action', '[a-z.]+')->name('policies.save');
    });
});

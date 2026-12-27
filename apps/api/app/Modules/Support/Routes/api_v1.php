<?php

declare(strict_types=1);

use App\Modules\Support\Http\Controllers\Admin\ChatAdminController;
use App\Modules\Support\Http\Controllers\Admin\SupportConfigAdminController;
use App\Modules\Support\Http\Controllers\Admin\TicketAdminController;
use App\Modules\Support\Http\Controllers\PublicSupportController;
use Illuminate\Support\Facades\Route;

// Visitors and signed-in customers on the public site. The Next.js server calls these with the site key; a
// visitor's chat is bound to an unguessable per-conversation token sent as X-Chat-Token.
Route::prefix('support')->as('support.public.')->middleware('site.key')->group(function () {
    Route::get('options', [PublicSupportController::class, 'options'])->middleware('throttle:60,1')->name('options');
    Route::get('survey/{token}', [PublicSupportController::class, 'survey'])->middleware('throttle:30,1')->name('survey');
    Route::post('survey/{token}', [PublicSupportController::class, 'submitSurvey'])->middleware('throttle:10,1')->name('survey.submit');

    Route::middleware('throttle:public-forms')->group(function () {
        Route::post('messages', [PublicSupportController::class, 'message'])->name('message');
        Route::post('chat', [PublicSupportController::class, 'chatStart'])->name('chat.start');
    });
    // Polled about every 3 seconds per open widget.
    Route::middleware('throttle:240,1')->group(function () {
        Route::get('chat/{conversation}', [PublicSupportController::class, 'chatView'])->name('chat.view');
        Route::post('chat/{conversation}/messages', [PublicSupportController::class, 'chatSend'])->name('chat.send');
        Route::post('chat/{conversation}/end', [PublicSupportController::class, 'chatEnd'])->name('chat.end');
        Route::post('chat/{conversation}/rating', [PublicSupportController::class, 'chatRate'])->name('chat.rate');
        Route::get('chat/{conversation}/files/{attachment}', [PublicSupportController::class, 'chatFile'])->name('chat.file');
    });
});

$staff = ['auth:sanctum', 'actor:staff', 'staff.ip', 'staff.mfa', 'staff.activity'];

Route::prefix('staff/support')->as('staff.support.')->middleware($staff)->group(function () {
    Route::middleware('permission:support.view')->group(function () {
        Route::get('tickets', [TicketAdminController::class, 'index'])->name('tickets');
        Route::get('stats', [TicketAdminController::class, 'stats'])->name('stats');
        Route::get('tickets/{ticket}', [TicketAdminController::class, 'show'])->name('tickets.show');
        Route::get('tickets/{ticket}/attachments/{attachment}', [TicketAdminController::class, 'attachment'])->middleware('throttle:120,1')->name('tickets.attachment');
    });
    Route::middleware('permission:support.reply')->group(function () {
        Route::post('tickets/{ticket}/messages', [TicketAdminController::class, 'reply'])->middleware('throttle:60,1')->name('tickets.reply');
        Route::patch('tickets/{ticket}', [TicketAdminController::class, 'update'])->name('tickets.update');
        Route::post('tickets/{ticket}/escalate', [TicketAdminController::class, 'escalate'])->name('tickets.escalate');
        Route::post('tickets/{ticket}/spam', [TicketAdminController::class, 'spam'])->name('tickets.spam');
    });
    // Departments, categories, SLA targets, canned replies and spam rules change how the whole desk behaves.
    Route::middleware('permission:support.manage')->group(function () {
        Route::get('config', [SupportConfigAdminController::class, 'show'])->name('config');
        Route::post('departments', [SupportConfigAdminController::class, 'saveDepartment'])->name('departments.create');
        Route::put('departments/{department}', [SupportConfigAdminController::class, 'saveDepartment'])->name('departments.update');
        Route::post('categories', [SupportConfigAdminController::class, 'saveCategory'])->name('categories.create');
        Route::put('categories/{category}', [SupportConfigAdminController::class, 'saveCategory'])->name('categories.update');
        Route::put('sla/{priority}', [SupportConfigAdminController::class, 'saveSla'])->name('sla.save');
        Route::post('canned', [SupportConfigAdminController::class, 'saveCanned'])->name('canned.create');
        Route::put('canned/{canned}', [SupportConfigAdminController::class, 'saveCanned'])->name('canned.update');
        Route::delete('canned/{canned}', [SupportConfigAdminController::class, 'deleteCanned'])->name('canned.delete');
        Route::post('spam-rules', [SupportConfigAdminController::class, 'saveSpamRule'])->name('spam.create');
        Route::put('spam-rules/{rule}', [SupportConfigAdminController::class, 'saveSpamRule'])->name('spam.update');
        Route::delete('spam-rules/{rule}', [SupportConfigAdminController::class, 'deleteSpamRule'])->name('spam.delete');
    });
});

Route::prefix('staff/chat')->as('staff.chat.')->middleware([...$staff, 'permission:chat.agent'])->group(function () {
    Route::post('presence', [ChatAdminController::class, 'presence'])->middleware('throttle:120,1')->name('presence');
    Route::get('queue', [ChatAdminController::class, 'queue'])->middleware('throttle:240,1')->name('queue');
    Route::get('history', [ChatAdminController::class, 'history'])->name('history');
    Route::get('{conversation}', [ChatAdminController::class, 'show'])->middleware('throttle:240,1')->name('show');
    Route::post('{conversation}/claim', [ChatAdminController::class, 'claim'])->name('claim');
    Route::post('{conversation}/messages', [ChatAdminController::class, 'send'])->middleware('throttle:120,1')->name('send');
    Route::post('{conversation}/transfer', [ChatAdminController::class, 'transfer'])->name('transfer');
    Route::post('{conversation}/end', [ChatAdminController::class, 'end'])->name('end');
    Route::post('{conversation}/ticket', [ChatAdminController::class, 'toTicket'])->name('ticket');
    Route::get('{conversation}/files/{attachment}', [ChatAdminController::class, 'file'])->name('file');
});

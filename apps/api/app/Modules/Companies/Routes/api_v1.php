<?php

declare(strict_types=1);

use App\Modules\Companies\Http\Controllers\ApiTokenController;
use App\Modules\Companies\Http\Controllers\InvitationController;
use App\Modules\Companies\Http\Controllers\MemberController;
use App\Modules\Companies\Http\Controllers\OrganizationController;
use Illuminate\Support\Facades\Route;

/*
 * Organisations (enterprise accounts). Interactive sessions and organisation-scoped API tokens can both
 * reach these routes; org.member resolves membership, role permissions and token scopes.
 */
Route::middleware(['auth:sanctum', 'actor:customer'])->prefix('organizations')->as('organizations.')->group(function () {
    Route::get('/', [OrganizationController::class, 'index'])->name('index');
    Route::get('roles', [OrganizationController::class, 'roles'])->name('roles');
    Route::post('/', [OrganizationController::class, 'store'])->middleware('abilities:session')->name('store');

    Route::prefix('{organization}')->middleware('org.member')->group(function () {
        Route::get('/', [OrganizationController::class, 'show'])->name('show');
        Route::patch('/', [OrganizationController::class, 'update'])->name('update');

        Route::get('members', [MemberController::class, 'index'])->name('members.index');
        Route::patch('members/{member}', [MemberController::class, 'update'])->name('members.update');
        Route::delete('members/{member}', [MemberController::class, 'destroy'])->name('members.destroy');

        // People, ownership and tokens are managed only from interactive sessions.
        Route::middleware('abilities:session')->group(function () {
            Route::post('leave', [MemberController::class, 'leave'])->name('leave');
            Route::post('transfer-ownership', [MemberController::class, 'transferOwnership'])->middleware('throttle:auth')->name('transfer-ownership');
            Route::get('invitations', [InvitationController::class, 'index'])->name('invitations.index');
            Route::post('invitations', [InvitationController::class, 'store'])->middleware('throttle:30,60')->name('invitations.store');
            Route::post('invitations/{invitation}/resend', [InvitationController::class, 'resend'])->name('invitations.resend');
            Route::delete('invitations/{invitation}', [InvitationController::class, 'destroy'])->name('invitations.destroy');
            Route::get('api-tokens', [ApiTokenController::class, 'index'])->name('api-tokens.index');
            Route::post('api-tokens', [ApiTokenController::class, 'store'])->name('api-tokens.store');
            Route::patch('api-tokens/{token}', [ApiTokenController::class, 'update'])->whereNumber('token')->name('api-tokens.update');
            Route::delete('api-tokens/{token}', [ApiTokenController::class, 'destroy'])->whereNumber('token')->name('api-tokens.destroy');
        });
    });
});

<?php

declare(strict_types=1);

use App\Modules\Companies\Http\Controllers\InvitationController;
use App\Modules\Companies\Http\Controllers\SsoDiscoveryController;
use App\Modules\Identity\Http\Controllers\AccountSecurityController;
use App\Modules\Identity\Http\Controllers\Admin\ActivityController;
use App\Modules\Identity\Http\Controllers\Admin\RoleController;
use App\Modules\Identity\Http\Controllers\Admin\SecurityAdminController;
use App\Modules\Identity\Http\Controllers\Admin\StaffUserController;
use App\Modules\Identity\Http\Controllers\AuthController;
use App\Modules\Identity\Http\Controllers\MfaController;
use App\Modules\Identity\Http\Controllers\PasswordController;
use App\Modules\Identity\Http\Controllers\SocialAuthController;
use App\Modules\Identity\Http\Controllers\StaffAuthController;
use Illuminate\Support\Facades\Route;

/*
 * Customer identity: /api/v1/auth/*      (tokens with abilities customer + session)
 * Staff identity:    /api/v1/staff/*     (separate table, tokens with abilities staff + session, MFA, IP rules)
 * Organisation routes live in app/Modules/Companies/Routes/api_v1.php.
 */

// ── Customers: public ────────────────────────────────────────────────────────
Route::prefix('auth')->as('auth.')->group(function () {
    Route::middleware('throttle:auth')->group(function () {
        Route::post('register', [AuthController::class, 'register'])->name('register');
        Route::post('login', [AuthController::class, 'login'])->name('login');
        Route::post('login/mfa', [AuthController::class, 'completeMfa'])->name('login.mfa');
        Route::post('password/forgot', [PasswordController::class, 'forgot'])->name('password.forgot');
        Route::post('password/reset', [PasswordController::class, 'reset'])->name('password.reset');
        Route::post('email/verify', [AuthController::class, 'verifyEmail'])->name('email.verify');
        Route::post('sso/discover', SsoDiscoveryController::class)->name('sso.discover');
        Route::post('social/{provider}/start', [SocialAuthController::class, 'start'])->whereAlpha('provider')->name('social.start');
        Route::post('social/{provider}/callback', [SocialAuthController::class, 'callback'])->whereAlpha('provider')->name('social.callback');
    });
    Route::get('social/providers', [SocialAuthController::class, 'providers'])->name('social.providers');
});
Route::post('invitations/preview', [InvitationController::class, 'preview'])->middleware('throttle:auth')->name('invitations.preview');

// ── Customers: signed in (interactive sessions only; API tokens cannot manage the account) ─────
Route::middleware(['auth:sanctum', 'actor:customer', 'abilities:session'])->group(function () {
    Route::prefix('auth')->as('auth.')->group(function () {
        Route::get('me', [AuthController::class, 'me'])->name('me');
        Route::patch('me', [AuthController::class, 'updateProfile'])->name('me.update');
        Route::post('logout', [AuthController::class, 'logout'])->name('logout');
        Route::post('password/change', [AuthController::class, 'changePassword'])->middleware('throttle:auth')->name('password.change');
        Route::post('email/resend', [AuthController::class, 'resendVerification'])->middleware('throttle:6,60')->name('email.resend');

        Route::get('mfa', [MfaController::class, 'status'])->name('mfa.status');
        Route::post('mfa/setup', [MfaController::class, 'setup'])->name('mfa.setup');
        Route::post('mfa/confirm', [MfaController::class, 'confirm'])->middleware('throttle:auth')->name('mfa.confirm');
        Route::post('mfa/disable', [MfaController::class, 'disable'])->middleware('throttle:auth')->name('mfa.disable');
        Route::post('mfa/recovery-codes', [MfaController::class, 'recoveryCodes'])->middleware('throttle:auth')->name('mfa.recovery-codes');

        Route::get('sessions', [AccountSecurityController::class, 'sessions'])->name('sessions');
        Route::delete('sessions', [AccountSecurityController::class, 'revokeOtherSessions'])->name('sessions.revoke-others');
        Route::delete('sessions/{session}', [AccountSecurityController::class, 'revokeSession'])->whereNumber('session')->name('sessions.revoke');
        Route::get('devices', [AccountSecurityController::class, 'devices'])->name('devices');
        Route::patch('devices/{device}', [AccountSecurityController::class, 'updateDevice'])->name('devices.update');
        Route::delete('devices/{device}', [AccountSecurityController::class, 'revokeDevice'])->name('devices.revoke');
        Route::delete('devices/{device}/trust', [AccountSecurityController::class, 'untrustDevice'])->name('devices.untrust');
        Route::get('login-history', [AccountSecurityController::class, 'loginHistory'])->name('login-history');
        Route::get('security-events', [AccountSecurityController::class, 'securityEvents'])->name('security-events');
        Route::get('notifications', [AccountSecurityController::class, 'notifications'])->name('notifications');
        Route::post('notifications/read', [AccountSecurityController::class, 'markNotificationsRead'])->name('notifications.read');

        Route::get('social-accounts', [SocialAuthController::class, 'accounts'])->name('social.accounts');
        Route::delete('social-accounts/{account}', [SocialAuthController::class, 'unlink'])->name('social.unlink');
        Route::post('social/{provider}/link', [SocialAuthController::class, 'startLink'])->whereAlpha('provider')->name('social.link');
    });
    Route::post('invitations/accept', [InvitationController::class, 'accept'])->middleware('throttle:auth')->name('invitations.accept');
});

// ── Staff: public (global staff IP allowlist applies) ───────────────────────
Route::prefix('staff/auth')->as('staff.auth.')->middleware('staff.ip')->group(function () {
    Route::middleware('throttle:auth')->group(function () {
        Route::post('login', [StaffAuthController::class, 'login'])->name('login');
        Route::post('login/mfa', [StaffAuthController::class, 'completeMfa'])->name('login.mfa');
        Route::post('password/forgot', [PasswordController::class, 'forgotStaff'])->name('password.forgot');
        Route::post('password/reset', [PasswordController::class, 'resetStaff'])->name('password.reset');
    });

    // Reachable with the 15-minute enrolment token as well as a full staff session.
    Route::middleware(['auth:sanctum', 'actor:staff,session,staff:mfa-setup', 'staff.ip'])->group(function () {
        Route::get('mfa', [MfaController::class, 'status'])->name('mfa.status');
        Route::post('mfa/setup', [MfaController::class, 'setup'])->name('mfa.setup');
        Route::post('mfa/confirm', [MfaController::class, 'confirm'])->middleware('throttle:auth')->name('mfa.confirm');
    });
});

// ── Staff: signed in with MFA ────────────────────────────────────────────────
Route::prefix('staff')->as('staff.')->middleware(['auth:sanctum', 'actor:staff', 'staff.ip', 'staff.mfa', 'staff.activity'])->group(function () {
    Route::prefix('auth')->as('auth.')->group(function () {
        Route::get('me', [StaffAuthController::class, 'me'])->name('me');
        Route::post('logout', [StaffAuthController::class, 'logout'])->name('logout');
        Route::post('password/change', [StaffAuthController::class, 'changePassword'])->middleware('throttle:auth')->name('password.change');
        Route::post('mfa/recovery-codes', [MfaController::class, 'recoveryCodes'])->middleware('throttle:auth')->name('mfa.recovery-codes');
        Route::get('sessions', [AccountSecurityController::class, 'sessions'])->name('sessions');
        Route::delete('sessions', [AccountSecurityController::class, 'revokeOtherSessions'])->name('sessions.revoke-others');
        Route::delete('sessions/{session}', [AccountSecurityController::class, 'revokeSession'])->whereNumber('session')->name('sessions.revoke');
        Route::get('login-history', [AccountSecurityController::class, 'loginHistory'])->name('login-history');
        Route::get('security-events', [AccountSecurityController::class, 'securityEvents'])->name('security-events');
        Route::get('notifications', [AccountSecurityController::class, 'notifications'])->name('notifications');
    });

    Route::middleware('permission:staff.manage')->group(function () {
        Route::get('users', [StaffUserController::class, 'index'])->name('users.index');
        Route::post('users', [StaffUserController::class, 'store'])->name('users.store');
        Route::get('users/{staffUser}', [StaffUserController::class, 'show'])->name('users.show');
        Route::patch('users/{staffUser}', [StaffUserController::class, 'update'])->name('users.update');
        Route::delete('users/{staffUser}/sessions', [StaffUserController::class, 'revokeSessions'])->name('users.sessions.revoke');
        Route::post('users/{staffUser}/reset-mfa', [StaffUserController::class, 'resetMfa'])->name('users.reset-mfa');
        Route::get('permissions', [RoleController::class, 'permissions'])->name('permissions.index');
        Route::get('roles', [RoleController::class, 'index'])->name('roles.index');
        Route::post('roles', [RoleController::class, 'store'])->name('roles.store');
        Route::patch('roles/{role}', [RoleController::class, 'update'])->name('roles.update');
        Route::delete('roles/{role}', [RoleController::class, 'destroy'])->name('roles.destroy');
    });

    Route::get('activity', ActivityController::class)->middleware('permission:audit.view')->name('activity');

    Route::prefix('security')->as('security.')->group(function () {
        Route::get('events', [SecurityAdminController::class, 'events'])->middleware('permission:security.view')->name('events');
        Route::get('ip-blocks', [SecurityAdminController::class, 'ipBlocks'])->middleware('permission:security.view')->name('ip-blocks.index');
        Route::post('ip-blocks', [SecurityAdminController::class, 'blockIp'])->middleware('permission:security.manage')->name('ip-blocks.store');
        Route::delete('ip-blocks/{block}', [SecurityAdminController::class, 'unblockIp'])->middleware('permission:security.manage')->name('ip-blocks.destroy');
    });

    Route::prefix('customers/{user}')->as('customers.')->group(function () {
        Route::get('sessions', [SecurityAdminController::class, 'customerSessions'])->middleware('permission:customers.view')->name('sessions');
        Route::delete('sessions', [SecurityAdminController::class, 'revokeCustomerSessions'])->middleware('permission:customers.manage')->name('sessions.revoke');
        Route::post('unlock', [SecurityAdminController::class, 'unlockCustomer'])->middleware('permission:customers.manage')->name('unlock');
    });
});

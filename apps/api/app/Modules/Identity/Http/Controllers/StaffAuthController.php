<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\Identity\Http\Resources\StaffUserResource;
use App\Modules\Identity\Models\AccessToken;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Identity\Services\LoginService;
use App\Modules\Identity\Services\SecurityNotifier;
use App\Modules\Identity\Services\SessionManager;
use App\Modules\Security\Services\SecurityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

/**
 * Staff (admin console) authentication: separate table, guard, token abilities and routes from customers.
 * Accounts are created by administrators. When MFA is required and not yet enrolled, sign-in returns a
 * 15-minute token that can only enrol MFA.
 */
final class StaffAuthController
{
    public const ABILITIES = ['staff', 'session'];

    public function __construct(private readonly LoginService $login, private readonly SecurityLog $security, private readonly SessionManager $sessions, private readonly SecurityNotifier $notifier) {}

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:320'],
            'password' => ['required', 'string', 'max:200'],
        ]);
        /** @var StaffUser $staff */
        $staff = $this->login->verifyPassword('staff', $data['email'], $data['password'], $request);

        if ($staff->hasMfaEnabled()) {
            return ApiResponse::ok(['mfa_required' => true, 'challenge_token' => $this->login->issueChallenge('staff', $staff, ['method' => 'password'])]);
        }
        if (config('nelsis.security.staff_mfa_required', true)) {
            return ApiResponse::ok([
                'mfa_required' => false,
                'mfa_enrollment_required' => true,
                'auth' => $this->login->finish('staff', $staff, $request, ['staff:mfa-setup'], 'password', false, notifyNewDevice: false, minutes: 15),
            ]);
        }

        return ApiResponse::ok(['mfa_required' => false, 'auth' => $this->login->finish('staff', $staff, $request, self::ABILITIES, 'password', false)]);
    }

    public function completeMfa(Request $request): JsonResponse
    {
        $data = $request->validate([
            'challenge_token' => ['required', 'string', 'max:2000'],
            'code' => ['required_without:recovery_code', 'nullable', 'string', 'max:10'],
            'recovery_code' => ['required_without:code', 'nullable', 'string', 'max:20'],
        ]);
        $r = $this->login->completeChallenge('staff', $data['challenge_token'], $data['code'] ?? null, $data['recovery_code'] ?? null, $request);

        return ApiResponse::ok(['auth' => $this->login->finish('staff', $r['user'], $request, self::ABILITIES, 'password'.($r['recovery'] ? '+recovery_code' : '+totp'), true)]);
    }

    public function logout(Request $request): JsonResponse
    {
        $token = $request->user()->currentAccessToken();
        if ($token instanceof AccessToken) {
            $token->delete();
        }
        $this->security->event('staff.logout', $request->user(), $request);

        return ApiResponse::noContent();
    }

    public function me(Request $request): JsonResponse
    {
        return ApiResponse::ok(new StaffUserResource($request->user()->load('roles.permissions')));
    }

    public function changePassword(Request $request): JsonResponse
    {
        /** @var StaffUser $staff */
        $staff = $request->user();
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:200'],
            'password' => ['required', 'string', Password::defaults(), 'max:200', 'confirmed'],
        ]);
        if (! Hash::check($data['current_password'], $staff->password)) {
            throw ApiException::make('auth.current_password_invalid', 'Your current password is incorrect.', 422, ['errors' => ['current_password' => ['Your current password is incorrect.']]]);
        }
        $staff->forceFill(['password' => $data['password'], 'has_password' => true, 'password_changed_at' => now()])->save();
        $current = $staff->currentAccessToken();
        $revoked = $this->sessions->revokeAll($staff, $current instanceof AccessToken ? $current->id : null);
        $this->security->event('password.changed', $staff, $request, 'warning', ['sessions_revoked' => $revoked]);
        $this->notifier->send($staff, 'password_changed');

        return ApiResponse::ok(['password_changed' => true, 'sessions_revoked' => $revoked]);
    }
}

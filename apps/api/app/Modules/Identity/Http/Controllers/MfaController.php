<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers;

use App\Core\Database\AuthModel;
use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Identity\Services\MfaService;
use App\Modules\Identity\Services\SecurityNotifier;
use App\Modules\Security\Services\SecurityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;

/** TOTP enrolment for the authenticated principal (customer or staff). */
final class MfaController
{
    public function __construct(private readonly MfaService $mfa, private readonly SecurityLog $security) {}

    public function setup(Request $request): JsonResponse
    {
        /** @var AuthModel $user */
        $user = $request->user();
        if ($user->getAttribute('mfa_enabled_at') !== null) {
            throw ApiException::make('mfa.already_enabled', 'Two-factor authentication is already enabled.', 409);
        }
        $secret = $this->mfa->newSecret();
        $user->forceFill(['mfa_secret' => $secret])->save();

        return ApiResponse::ok([
            'secret' => $secret,
            'otpauth_url' => $this->mfa->otpauthUrl((string) $user->getAttribute('email'), $secret),
        ]);
    }

    public function confirm(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:10']]);
        /** @var AuthModel $user */
        $user = $request->user();
        $secret = $user->getAttribute('mfa_secret');
        if ($user->getAttribute('mfa_enabled_at') !== null || ! is_string($secret)) {
            throw ApiException::make('mfa.no_pending_setup', 'Start setup before confirming a code.', 409);
        }
        if (! $this->mfa->verify($user, $secret, $data['code'])) {
            throw ApiException::make('auth.mfa_invalid', 'The verification code is incorrect.', 422);
        }

        $user->forceFill(['mfa_enabled_at' => now()])->save();
        $codes = $this->mfa->regenerateRecoveryCodes($user);
        $this->security->event('mfa.enabled', $user, $request);
        app(SecurityNotifier::class)->send($user, 'mfa_enabled');

        // An enrolment-only staff token is exchanged for nothing: the staff member signs in again with MFA.
        $token = $user->currentAccessToken();
        if ($user instanceof StaffUser && $token instanceof PersonalAccessToken && ! $token->can('staff')) {
            $token->delete();
        }

        return ApiResponse::ok(['mfa_enabled' => true, 'recovery_codes' => $codes]);
    }

    public function disable(Request $request): JsonResponse
    {
        $data = $request->validate(['password' => ['required', 'string'], 'code' => ['required', 'string', 'max:10']]);
        /** @var AuthModel $user */
        $user = $request->user();
        if ($user instanceof StaffUser && config('nelsis.security.staff_mfa_required', true)) {
            throw ApiException::make('mfa.required_for_staff', 'Two-factor authentication cannot be turned off for staff accounts.', 403);
        }
        if (! Hash::check($data['password'], $user->getAuthPassword())
            || ! $this->mfa->verify($user, (string) $user->getAttribute('mfa_secret'), $data['code'])) {
            throw ApiException::make('auth.reauth_failed', 'Password or verification code is incorrect.', 422);
        }
        $this->mfa->clear($user);
        // Trusted devices only made sense with MFA; forget them.
        $user->devices()->update(['trusted_until' => null]);
        $this->security->event('mfa.disabled', $user, $request, 'warning');
        app(SecurityNotifier::class)->send($user, 'mfa_disabled');

        return ApiResponse::ok(['mfa_enabled' => false]);
    }

    public function status(Request $request): JsonResponse
    {
        /** @var AuthModel $user */
        $user = $request->user();

        return ApiResponse::ok([
            'enabled' => $user->getAttribute('mfa_enabled_at') !== null,
            'pending_setup' => $user->getAttribute('mfa_enabled_at') === null && $user->getAttribute('mfa_secret') !== null,
            'recovery_codes_remaining' => $user->getAttribute('mfa_enabled_at') !== null ? $this->mfa->remainingRecoveryCodes($user) : 0,
            'required' => $user instanceof StaffUser && (bool) config('nelsis.security.staff_mfa_required', true),
        ]);
    }

    public function recoveryCodes(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:10']]);
        /** @var AuthModel $user */
        $user = $request->user();
        if ($user->getAttribute('mfa_enabled_at') === null || ! $this->mfa->verify($user, (string) $user->getAttribute('mfa_secret'), $data['code'])) {
            throw ApiException::make('auth.mfa_invalid', 'The verification code is incorrect.', 422);
        }
        $this->security->event('mfa.recovery_codes_regenerated', $user, $request);
        app(SecurityNotifier::class)->send($user, 'recovery_codes_regenerated');

        return ApiResponse::ok(['recovery_codes' => $this->mfa->regenerateRecoveryCodes($user)]);
    }
}

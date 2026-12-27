<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\Identity\Services\SecurityNotifier;
use App\Modules\Security\Services\SecurityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rules\Password as PasswordRule;

/**
 * Password reset for customers (broker "users") and staff (broker "staff"). The request endpoint always
 * answers 202 so it cannot be used to discover which emails have accounts.
 */
final class PasswordController
{
    public function __construct(private readonly SecurityLog $security) {}

    public function forgot(Request $request, string $broker = 'users'): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'string', 'email', 'max:320']]);
        Password::broker($broker)->sendResetLink(['email' => mb_strtolower($data['email'])]);

        return ApiResponse::accepted(['message' => 'If an account exists for this email, a reset link has been sent.']);
    }

    public function reset(Request $request, string $broker = 'users'): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:200'],
            'email' => ['required', 'string', 'email', 'max:320'],
            'password' => ['required', 'string', PasswordRule::defaults(), 'max:200', 'confirmed'],
        ]);

        $status = Password::broker($broker)->reset(
            ['email' => mb_strtolower($data['email']), 'token' => $data['token'], 'password' => $data['password'], 'password_confirmation' => $request->input('password_confirmation')],
            function ($user, string $password) use ($request) {
                $user->forceFill([
                    'password' => $password, 'remember_token' => null, 'has_password' => true, 'password_changed_at' => now(),
                    // Proving control of the inbox ends a lockout.
                    'locked_until' => null, 'failures_reset_at' => now(),
                ])->save();
                $user->tokens()->where('kind', 'session')->delete(); // sign out everywhere (API tokens are kept)
                $this->security->event('password.reset', $user, $request, 'warning');
                app(SecurityNotifier::class)->send($user, 'password_changed');
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw ApiException::make('auth.reset_token_invalid', 'This password reset link is invalid or has expired.', 422);
        }

        return ApiResponse::ok(['password_reset' => true]);
    }

    public function forgotStaff(Request $request): JsonResponse
    {
        return $this->forgot($request, 'staff');
    }

    public function resetStaff(Request $request): JsonResponse
    {
        return $this->reset($request, 'staff');
    }
}

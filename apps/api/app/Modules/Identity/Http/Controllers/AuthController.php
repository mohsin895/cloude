<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\Customers\Services\CustomerRegistrar;
use App\Modules\Identity\Http\Resources\UserResource;
use App\Modules\Identity\Models\AccessToken;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\EmailVerificationLink;
use App\Modules\Identity\Services\LoginService;
use App\Modules\Identity\Services\SecurityNotifier;
use App\Modules\Identity\Services\SessionManager;
use App\Modules\Security\Services\SecurityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/** Customer authentication: registration, sign-in with MFA, sign-out, profile, password and email verification. */
final class AuthController
{
    public const ABILITIES = ['customer', 'session'];

    public function __construct(
        private readonly LoginService $login,
        private readonly SecurityLog $security,
        private readonly SessionManager $sessions,
        private readonly SecurityNotifier $notifier,
    ) {}

    public function register(Request $request, CustomerRegistrar $registrar): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'string', 'email:rfc', 'max:320', Rule::unique('users', 'email')],
            'password' => ['required', 'string', Password::defaults(), 'max:200'],
            'company' => ['nullable', 'string', 'max:160'],
            'country_code' => ['nullable', 'string', 'size:2', Rule::exists('countries', 'code')],
            'currency' => ['nullable', 'string', 'size:3', Rule::in(config('nelsis.money.enabled_currencies'))],
            'timezone' => ['nullable', 'timezone:all'],
            'marketing_consent' => ['sometimes', 'boolean'],
            'accept_terms' => ['accepted'],
        ]);

        $user = $registrar->register($data + ['source' => $request->attributes->get('via_website') ? 'website' : 'api']);
        $user->sendEmailVerificationNotification();
        $this->security->event('customer.registered', $user, $request);
        $auth = $this->login->finish('customer', $user, $request, self::ABILITIES, 'password', false, notifyNewDevice: false);

        return ApiResponse::created(['user' => new UserResource($user->load('organizations')), 'auth' => $auth]);
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:320'],
            'password' => ['required', 'string', 'max:200'],
            'remember' => ['sometimes', 'boolean'],
        ]);
        $remember = (bool) ($data['remember'] ?? false);
        /** @var User $user */
        $user = $this->login->verifyPassword('customer', $data['email'], $data['password'], $request);

        if ($user->hasMfaEnabled()) {
            if ($this->login->trustedDevice($user, $request)) {
                return ApiResponse::ok(['mfa_required' => false, 'auth' => $this->login->finish('customer', $user, $request, self::ABILITIES, 'password+trusted_device', true, $remember)]);
            }

            return ApiResponse::ok(['mfa_required' => true, 'challenge_token' => $this->login->issueChallenge('customer', $user, ['remember' => $remember, 'method' => 'password'])]);
        }

        return ApiResponse::ok(['mfa_required' => false, 'auth' => $this->login->finish('customer', $user, $request, self::ABILITIES, 'password', false, $remember)]);
    }

    public function completeMfa(Request $request): JsonResponse
    {
        $data = $request->validate([
            'challenge_token' => ['required', 'string', 'max:2000'],
            'code' => ['required_without:recovery_code', 'nullable', 'string', 'max:10'],
            'recovery_code' => ['required_without:code', 'nullable', 'string', 'max:20'],
            'trust_device' => ['sometimes', 'boolean'],
        ]);
        $r = $this->login->completeChallenge('customer', $data['challenge_token'], $data['code'] ?? null, $data['recovery_code'] ?? null, $request);
        $method = ($r['context']['method'] ?? 'password').($r['recovery'] ? '+recovery_code' : '+totp');
        // A recovery code proves less about the device than a TOTP code: never trust the device on one.
        $trust = (bool) ($data['trust_device'] ?? false) && ! $r['recovery'];

        return ApiResponse::ok(['auth' => $this->login->finish('customer', $r['user'], $request, self::ABILITIES, $method, true, (bool) ($r['context']['remember'] ?? false), $trust)]);
    }

    public function logout(Request $request): JsonResponse
    {
        $token = $request->user()->currentAccessToken();
        if ($token instanceof AccessToken) {
            $token->delete();
        }
        $this->security->event('customer.logout', $request->user(), $request);

        return ApiResponse::noContent();
    }

    public function me(Request $request): JsonResponse
    {
        return ApiResponse::ok(new UserResource($request->user()->load('organizations')));
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'min:2', 'max:120'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:32', 'regex:/^\+?[0-9 ()-]{6,32}$/'],
            'country_code' => ['sometimes', 'nullable', 'string', 'size:2', Rule::exists('countries', 'code')],
            'timezone' => ['sometimes', 'nullable', 'timezone:all'],
            'locale' => ['sometimes', 'string', Rule::in(['en', 'bn'])],
        ]);
        $request->user()->update($data);

        return ApiResponse::ok(new UserResource($request->user()->fresh()->load('organizations')));
    }

    /** Changes (or, for social-only accounts, sets) the password and signs out every other session. */
    public function changePassword(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $request->validate([
            'current_password' => [$user->has_password ? 'required' : 'nullable', 'string', 'max:200'],
            'password' => ['required', 'string', Password::defaults(), 'max:200', 'confirmed'],
        ]);
        if ($user->has_password && ! Hash::check((string) $data['current_password'], $user->password)) {
            throw ApiException::make('auth.current_password_invalid', 'Your current password is incorrect.', 422, ['errors' => ['current_password' => ['Your current password is incorrect.']]]);
        }
        if (Hash::check($data['password'], $user->password)) {
            throw ApiException::make('auth.password_reused', 'Choose a password different from your current one.', 422, ['errors' => ['password' => ['Choose a password different from your current one.']]]);
        }
        $hadPassword = $user->has_password;
        $user->forceFill(['password' => $data['password'], 'has_password' => true, 'password_changed_at' => now()])->save();

        $current = $user->currentAccessToken();
        $revoked = $this->sessions->revokeAll($user, $current instanceof AccessToken ? $current->id : null);
        $this->security->event($hadPassword ? 'password.changed' : 'password.set', $user, $request, 'warning', ['sessions_revoked' => $revoked]);
        $this->notifier->send($user, $hadPassword ? 'password_changed' : 'password_set');

        return ApiResponse::ok(['password_changed' => true, 'sessions_revoked' => $revoked]);
    }

    public function verifyEmail(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id' => ['required', 'string', 'size:26'],
            'hash' => ['required', 'string', 'size:40'],
            'expires' => ['required', 'integer'],
            'signature' => ['required', 'string', 'size:64'],
        ]);
        $user = User::query()->find($data['id']);
        if (! $user || ! EmailVerificationLink::valid($user, $data['hash'], (int) $data['expires'], $data['signature'])) {
            throw ApiException::make('auth.verification_link_invalid', 'This verification link is invalid or has expired.', 422);
        }
        if (! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
            $this->security->event('customer.email_verified', $user, $request);
        }

        return ApiResponse::ok(['email_verified' => true]);
    }

    public function resendVerification(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $user->hasVerifiedEmail()) {
            $user->sendEmailVerificationNotification();
        }

        return ApiResponse::accepted(['sent' => ! $user->hasVerifiedEmail()]);
    }
}

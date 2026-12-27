<?php

declare(strict_types=1);

namespace App\Modules\Identity\Services;

use App\Core\Database\AuthModel;
use App\Core\Exceptions\ApiException;
use App\Core\Support\Time\TimePresenter;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserDevice;
use App\Modules\Security\Models\SecurityEvent;
use App\Modules\Security\Services\BruteForceGuard;
use App\Modules\Security\Services\IpRules;
use App\Modules\Security\Services\SecurityLog;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Sign-in for both guards: password check, account lockout, brute-force detection, MFA challenge,
 * trusted devices and session issuance.
 *
 *  guard "customer" → users,        session abilities [customer, session]
 *  guard "staff"    → staff_users,  session abilities [staff, session]  (or [staff:mfa-setup] until MFA is enrolled)
 */
final class LoginService
{
    public function __construct(
        private readonly SecurityLog $security,
        private readonly MfaService $mfa,
        private readonly BruteForceGuard $bruteForce,
        private readonly DeviceRegistry $devices,
        private readonly SessionManager $sessions,
        private readonly SecurityNotifier $notifier,
        private readonly TimePresenter $time,
    ) {}

    public function verifyPassword(string $guard, string $email, string $password, Request $request): AuthModel
    {
        $email = Str::lower(trim($email));
        $model = $guard === 'staff' ? StaffUser::class : User::class;
        /** @var AuthModel|null $user */
        $user = $model::query()->where('email', $email)->first();

        $this->ensureNotLocked($guard, $email, $user, $request);

        // Always run one hash verification (argon2id) so response time does not reveal whether the account exists.
        $valid = Hash::check($password, $user?->getAuthPassword() ?? self::dummyHash());
        if ($user !== null && ! $user->getAttribute('has_password')) {
            $valid = false; // account created through social sign-in and no password set yet
        }
        if (! $user || ! $valid) {
            $this->recordFailure($guard, $email, $user, $request, 'invalid_credentials');
            throw ApiException::make('auth.invalid_credentials', 'The email or password is incorrect.', 401);
        }
        if ($user->getAttribute('status') !== 'active') {
            $this->security->loginAttempt($guard, $email, $request, false, 'account_'.$user->getAttribute('status'));
            throw ApiException::make('auth.account_inactive', 'This account is not active. Contact support.', 403);
        }
        if ($user instanceof StaffUser && ! IpRules::allows($request->ip(), $user->allowed_ips ?? [])) {
            $this->security->loginAttempt($guard, $email, $request, false, 'ip_not_allowed');
            $this->security->event('staff.ip_rejected', $user, $request, 'warning');
            throw ApiException::make('auth.ip_not_allowed', 'Sign-in is not allowed from this network.', 403);
        }
        if (Hash::needsRehash($user->getAuthPassword())) {
            $user->forceFill(['password' => $password])->saveQuietly();
        }

        return $user;
    }

    /** Device trust lets a customer skip the code on a browser they marked as trusted. Never for staff. */
    public function trustedDevice(AuthModel $user, Request $request): ?UserDevice
    {
        if ($user instanceof StaffUser) {
            return null;
        }
        $device = $this->devices->find($user, $request);

        return $device?->isTrusted() ? $device : null;
    }

    /** @param array<string, mixed> $context carried through the challenge (e.g. remember) */
    public function issueChallenge(string $guard, AuthModel $user, array $context = []): string
    {
        return Crypt::encryptString(json_encode([
            'g' => $guard, 'sub' => $user->getKey(), 'n' => Str::random(24), 'ctx' => $context,
            'exp' => now()->addSeconds((int) config('nelsis.security.mfa.challenge_ttl_seconds'))->getTimestamp(),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Verifies a TOTP or recovery code for a challenge. A challenge is single-use and allows a limited
     * number of attempts; failures count towards the account lockout.
     *
     * @return array{user: AuthModel, context: array<string, mixed>, recovery: bool}
     */
    public function completeChallenge(string $guard, string $token, ?string $code, ?string $recoveryCode, Request $request): array
    {
        try {
            $payload = json_decode(Crypt::decryptString($token), true, 8, JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            throw ApiException::make('auth.challenge_invalid', 'The sign-in challenge is invalid or expired. Sign in again.', 401);
        }
        if (($payload['g'] ?? null) !== $guard || ($payload['exp'] ?? 0) < time()) {
            throw ApiException::make('auth.challenge_invalid', 'The sign-in challenge is invalid or expired. Sign in again.', 401);
        }
        $nonce = (string) $payload['n'];
        if (Cache::has('mfa:challenge:used:'.$nonce)) {
            throw ApiException::make('auth.challenge_used', 'This sign-in challenge was already used. Sign in again.', 401);
        }
        Cache::add('mfa:challenge:attempts:'.$nonce, 0, 600);
        if (Cache::increment('mfa:challenge:attempts:'.$nonce) > (int) config('nelsis.security.mfa.challenge_max_attempts')) {
            throw ApiException::make('auth.challenge_exhausted', 'Too many incorrect codes. Sign in again.', 401);
        }

        $model = $guard === 'staff' ? StaffUser::class : User::class;
        /** @var AuthModel $user */
        $user = $model::query()->findOrFail($payload['sub']);
        $email = (string) $user->getAttribute('email');
        $this->ensureNotLocked($guard, $email, $user, $request);

        $usingRecovery = ($code === null || $code === '') && $recoveryCode !== null && $recoveryCode !== '';
        if ($usingRecovery) {
            $key = 'mfa-recovery:'.$user->getMorphClass().':'.$user->getKey();
            if (RateLimiter::tooManyAttempts($key, (int) config('nelsis.security.mfa.recovery_attempts_per_hour'))) {
                throw ApiException::make('auth.recovery_rate_limited', 'Too many recovery code attempts. Try again later.', 429,
                    ['retry_after_seconds' => RateLimiter::availableIn($key)]);
            }
            $ok = $this->mfa->consumeRecoveryCode($user, $recoveryCode);
            if (! $ok) {
                RateLimiter::hit($key, 3600); // only wrong guesses count
            }
        } else {
            $ok = $code !== null && $this->mfa->verify($user, (string) $user->getAttribute('mfa_secret'), $code);
        }

        if (! $ok) {
            $this->recordFailure($guard, $email, $user, $request, 'mfa_failed');
            throw ApiException::make('auth.mfa_invalid', 'The verification code is incorrect.', 401);
        }
        Cache::put('mfa:challenge:used:'.$nonce, 1, 600);

        if ($usingRecovery) {
            $remaining = $this->mfa->remainingRecoveryCodes($user);
            $this->security->event('mfa.recovery_code_used', $user, $request, 'warning', ['remaining' => $remaining]);
            $this->notifier->send($user, 'recovery_code_used', ['remaining' => $remaining]);
            if ($remaining <= 2) {
                $this->notifier->send($user, 'recovery_codes_low', ['remaining' => $remaining]);
            }
        }

        return ['user' => $user, 'context' => (array) ($payload['ctx'] ?? []), 'recovery' => $usingRecovery];
    }

    /**
     * Completes a successful sign-in: records the device (notifying about new devices), optionally trusts
     * it for MFA, issues the session token and resets failure counters.
     *
     * @param  list<string>  $abilities
     * @return array<string, mixed>
     */
    public function finish(string $guard, AuthModel $user, Request $request, array $abilities, string $method, bool $mfaVerified, bool $remember = false, bool $trustDevice = false, bool $notifyNewDevice = true, ?int $minutes = null): array
    {
        [$device, $isNew] = $this->devices->touch($user, $request);
        if ($trustDevice && $device && $mfaVerified && $user instanceof User) {
            $device->forceFill(['trusted_until' => now()->addDays((int) config('nelsis.security.mfa.device_trust_days'))])->save();
        }

        $minutes ??= $guard === 'staff'
            ? (int) config('nelsis.security.sessions.staff_minutes')
            : (int) config($remember ? 'nelsis.security.sessions.customer_remember_minutes' : 'nelsis.security.sessions.customer_minutes');
        $auth = $this->sessions->issue($user, $abilities, $request, $device, $method, $mfaVerified, $minutes);

        $user->forceFill(['last_login_at' => now(), 'last_login_ip' => $request->ip(), 'failures_reset_at' => now()])->save();
        $this->security->loginAttempt($guard, (string) $user->getAttribute('email'), $request, true);
        $this->security->event($guard.'.login', $user, $request, context: ['method' => $method, 'new_device' => $isNew, 'session_id' => $auth['session_id']]);

        if ($isNew && $notifyNewDevice) {
            $this->notifier->send($user, 'new_device', [
                'device' => $device instanceof UserDevice ? $device->label : UserAgent::parse($request->userAgent())['label'],
                'ip' => $request->ip(), 'time' => $this->time->iso(now()),
            ]);
        }

        return $auth + ['device_trusted' => (bool) $device?->isTrusted()];
    }

    private function ensureNotLocked(string $guard, string $email, ?AuthModel $user, Request $request): void
    {
        $until = $user?->getAttribute('locked_until');
        $locked = $until instanceof CarbonImmutable && $until->isFuture();
        if (! $user) {
            // Unknown emails behave like real ones so lockout cannot be used to discover accounts.
            $cfg = config('nelsis.security.lockout');
            $locked = $this->security->failuresSince($guard, $email, now()->subSeconds((int) $cfg['window_seconds'])) >= (int) $cfg['threshold'];
        }
        if ($locked) {
            $this->security->loginAttempt($guard, $email, $request, false, 'locked_out');
            throw ApiException::make('auth.locked_out', 'Too many failed sign-in attempts. Try again later or reset your password.', 429, [
                'retry_after_seconds' => $until instanceof CarbonImmutable ? max(1, (int) now()->diffInSeconds($until)) : (int) config('nelsis.security.lockout.window_seconds'),
            ]);
        }
    }

    private function recordFailure(string $guard, string $email, ?AuthModel $user, Request $request, string $reason): void
    {
        $this->security->loginAttempt($guard, $email, $request, false, $reason);
        $this->bruteForce->afterFailure($request);
        if (! $user) {
            return;
        }
        $cfg = config('nelsis.security.lockout');
        $since = collect([
            now()->subSeconds((int) $cfg['window_seconds']),
            $user->getAttribute('failures_reset_at'),
        ])->filter()->max();
        if ($this->security->failuresSince($guard, $email, $since) < (int) $cfg['threshold']) {
            return;
        }

        $previous = SecurityEvent::query()->where(['type' => 'account.locked', 'actor_type' => $user->getMorphClass(), 'actor_id' => $user->getKey()])
            ->where('created_at', '>=', now()->subDay())->count();
        $minutes = (int) min((int) $cfg['max_minutes'], (int) $cfg['base_minutes'] * (2 ** $previous));
        $user->forceFill(['locked_until' => now()->addMinutes($minutes), 'failures_reset_at' => now()])->save();
        $this->security->event('account.locked', $user, $request, 'warning', ['minutes' => $minutes, 'reason' => $reason]);
        $this->notifier->send($user, 'account_locked', ['minutes' => $minutes]);
    }

    private static function dummyHash(): string
    {
        return Cache::rememberForever('auth:dummy-hash:'.config('hashing.driver'), fn () => Hash::make(Str::random(32)));
    }
}

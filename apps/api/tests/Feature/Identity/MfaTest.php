<?php

declare(strict_types=1);

use App\Modules\Identity\Models\User;
use App\Modules\Identity\Notifications\SecurityAlert;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use PragmaRX\Google2FA\Google2FA;

beforeEach(function () {
    Notification::fake();
    RateLimiter::for('auth', fn () => Limit::none()); // request limiter tested elsewhere
});

/** Simulates the next 30-second step: forgets the replay marker so a current code is accepted again. */
function nextStep(User $user, string $secret): string
{
    Cache::forget('mfa:last-step:'.$user->getMorphClass().':'.$user->getKey());

    return (new Google2FA)->getCurrentOtp($secret);
}

/** @return array{0: User, 1: string, 2: list<string>} user, secret, recovery codes */
function enrolMfa($test, ?User $user = null): array
{
    $user ??= $test->customer();
    $token = $test->signIn($user);
    $secret = $test->postJson(api('auth/mfa/setup'), [], $test->bearer($token))->assertOk()->json('data.secret');
    $codes = $test->postJson(api('auth/mfa/confirm'), ['code' => (new Google2FA)->getCurrentOtp($secret)], $test->bearer($token))->assertOk()->json('data.recovery_codes');

    return [$user->fresh(), $secret, $codes];
}

function challenge($test, User $user, array $headers = []): string
{
    return $test->postJson(api('auth/login'), ['email' => $user->email, 'password' => 'Correct-Horse-9'], $headers)
        ->assertOk()->assertJsonPath('data.mfa_required', true)->assertJsonMissingPath('data.auth')->json('data.challenge_token');
}

it('enrols TOTP with recovery codes and notifies the user', function () {
    [$user, $secret, $codes] = enrolMfa($this);

    expect($codes)->toHaveCount(8)->and($codes[0])->toMatch('/^[a-z0-9]{5}-[a-z0-9]{5}$/');
    Notification::assertSentTo($user, SecurityAlert::class, fn ($n) => $n->type === 'mfa_enabled');
    $token = $this->postJson(api('auth/login/mfa'), ['challenge_token' => challenge($this, $user), 'code' => $this->totp($secret)])->assertOk()->json('data.auth.token');
    $this->getJson(api('auth/mfa'), $this->bearer($token))->assertJsonPath('data.enabled', true)->assertJsonPath('data.recovery_codes_remaining', 8);
});

it('rejects a wrong confirmation code during setup', function () {
    $token = $this->signIn($this->customer());
    $this->postJson(api('auth/mfa/setup'), [], $this->bearer($token))->assertOk();
    $this->postJson(api('auth/mfa/confirm'), ['code' => '000000'], $this->bearer($token))->assertStatus(422);
});

it('refuses replayed TOTP codes and single-use challenges', function () {
    [$user, $secret] = enrolMfa($this);
    $now = (new Google2FA)->getCurrentOtp($secret); // already used to confirm enrolment

    $c = challenge($this, $user);
    $this->postJson(api('auth/login/mfa'), ['challenge_token' => $c, 'code' => $now])->assertUnauthorized()->assertJsonPath('code', 'auth.mfa_invalid');
    $this->postJson(api('auth/login/mfa'), ['challenge_token' => $c, 'code' => $this->totp($secret)])->assertOk();
    $this->postJson(api('auth/login/mfa'), ['challenge_token' => $c, 'code' => $this->totp($secret, 0)])->assertUnauthorized()->assertJsonPath('code', 'auth.challenge_used');
});

it('burns a challenge after too many wrong codes', function () {
    [$user] = enrolMfa($this);
    $c = challenge($this, $user);
    foreach (range(1, 4) as $i) {
        $this->postJson(api('auth/login/mfa'), ['challenge_token' => $c, 'code' => '111111'])->assertUnauthorized();
    }
    // the fifth wrong code locks the account (failures count towards lockout) …
    $this->postJson(api('auth/login/mfa'), ['challenge_token' => $c, 'code' => '111111'])->assertUnauthorized();
    // … and the challenge is exhausted regardless
    $this->postJson(api('auth/login/mfa'), ['challenge_token' => $c, 'code' => '111111'])->assertUnauthorized()->assertJsonPath('code', 'auth.challenge_exhausted');
    expect($user->fresh()->locked_until)->not->toBeNull();
});

it('accepts each recovery code once, warns when running low, and never trusts the device on one', function () {
    [$user, , $codes] = enrolMfa($this);

    $this->postJson(api('auth/login/mfa'), ['challenge_token' => challenge($this, $user, $this->device()), 'recovery_code' => strtoupper($codes[0]), 'trust_device' => true], $this->device())
        ->assertOk()->assertJsonPath('data.auth.device_trusted', false);
    $this->postJson(api('auth/login/mfa'), ['challenge_token' => challenge($this, $user), 'recovery_code' => $codes[0]])->assertUnauthorized();
    Notification::assertSentTo($user, SecurityAlert::class, fn ($n) => $n->type === 'recovery_code_used' && $n->context['remaining'] === 7);

    foreach (array_slice($codes, 1, 5) as $code) {
        $this->postJson(api('auth/login/mfa'), ['challenge_token' => challenge($this, $user), 'recovery_code' => $code])->assertOk();
    }
    Notification::assertSentTo($user, SecurityAlert::class, fn ($n) => $n->type === 'recovery_codes_low' && $n->context['remaining'] === 2);
});

it('rate limits recovery code guessing', function () {
    [$user] = enrolMfa($this);
    foreach (range(1, 5) as $i) {
        $user->forceFill(['locked_until' => null, 'failures_reset_at' => now()->addMinute()])->save(); // isolate from account lockout
        $this->postJson(api('auth/login/mfa'), ['challenge_token' => challenge($this, $user), 'recovery_code' => 'aaaaa-bbbbb'])->assertUnauthorized();
    }
    $user->forceFill(['locked_until' => null, 'failures_reset_at' => now()->addMinute()])->save(); // isolate from account lockout
    $this->postJson(api('auth/login/mfa'), ['challenge_token' => challenge($this, $user), 'recovery_code' => 'aaaaa-bbbbb'])
        ->assertStatus(429)->assertJsonPath('code', 'auth.recovery_rate_limited');
});

it('skips the code on a trusted device until trust is removed', function () {
    [$user, $secret] = enrolMfa($this);
    $device = $this->device();

    $token = $this->postJson(api('auth/login/mfa'), ['challenge_token' => challenge($this, $user, $device), 'code' => $this->totp($secret), 'trust_device' => true], $device)
        ->assertOk()->assertJsonPath('data.auth.device_trusted', true)->json('data.auth.token');

    $this->postJson(api('auth/login'), ['email' => $user->email, 'password' => 'Correct-Horse-9'], $device)->assertOk()->assertJsonPath('data.mfa_required', false);
    challenge($this, $user, $this->device('device-bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb')); // another browser still needs the code

    $deviceId = $this->getJson(api('auth/devices'), $this->bearer($token, $device))->json('data.0.id');
    $this->deleteJson(api("auth/devices/{$deviceId}/trust"), [], $this->bearer($token, $device))->assertOk();
    challenge($this, $user, $device);
});

it('turns MFA off only with password and code, forgetting trusted devices', function () {
    [$user, $secret] = enrolMfa($this);
    $token = $this->postJson(api('auth/login/mfa'), ['challenge_token' => challenge($this, $user, $this->device()), 'code' => $this->totp($secret), 'trust_device' => true], $this->device())->json('data.auth.token');

    $this->postJson(api('auth/mfa/disable'), ['password' => 'wrong', 'code' => nextStep($user, $secret)], $this->bearer($token))->assertStatus(422);
    $this->postJson(api('auth/mfa/disable'), ['password' => 'Correct-Horse-9', 'code' => nextStep($user, $secret)], $this->bearer($token))->assertOk();

    expect($user->fresh()->hasMfaEnabled())->toBeFalse()->and($user->devices()->whereNotNull('trusted_until')->count())->toBe(0);
    Notification::assertSentTo($user, SecurityAlert::class, fn ($n) => $n->type === 'mfa_disabled');
});

it('regenerates recovery codes with a valid code only', function () {
    [$user, $secret] = enrolMfa($this);
    $token = $this->postJson(api('auth/login/mfa'), ['challenge_token' => challenge($this, $user), 'code' => $this->totp($secret)])->json('data.auth.token');

    $this->postJson(api('auth/mfa/recovery-codes'), ['code' => '000000'], $this->bearer($token))->assertStatus(422);
    $this->postJson(api('auth/mfa/recovery-codes'), ['code' => nextStep($user, $secret)], $this->bearer($token))->assertOk()->assertJsonCount(8, 'data.recovery_codes');
});

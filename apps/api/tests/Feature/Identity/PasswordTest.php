<?php

declare(strict_types=1);

use App\Modules\Identity\Notifications\SecurityAlert;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Notification;

beforeEach(fn () => Notification::fake());

it('sends a reset link without revealing whether the email has an account', function () {
    $user = $this->customer(['email' => 'known@example.com']);
    $this->postJson(api('auth/password/forgot'), ['email' => 'nobody@example.com'])->assertStatus(202);
    $this->postJson(api('auth/password/forgot'), ['email' => 'KNOWN@example.com'])->assertStatus(202);

    Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $n) use ($user) {
        expect($n->toMail($user)->actionUrl)->toStartWith(config('nelsis.portal_url').'/reset-password?token=');

        return true;
    });
});

it('resets the password with a valid token, signs out everywhere and alerts', function () {
    $user = $this->customer(['email' => 'reset@example.com']);
    $old = $this->signIn($user);
    $token = Password::broker('users')->createToken($user);

    $this->postJson(api('auth/password/reset'), ['token' => 'bad', 'email' => 'reset@example.com', 'password' => 'Brand-New-Pass1', 'password_confirmation' => 'Brand-New-Pass1'])->assertStatus(422);
    $this->postJson(api('auth/password/reset'), ['token' => $token, 'email' => 'reset@example.com', 'password' => 'Brand-New-Pass1', 'password_confirmation' => 'Brand-New-Pass1'])->assertOk();

    $this->getJson(api('auth/me'), $this->bearer($old))->assertUnauthorized();
    $this->postJson(api('auth/login'), ['email' => 'reset@example.com', 'password' => 'Brand-New-Pass1'])->assertOk();
    Notification::assertSentTo($user, SecurityAlert::class, fn ($n) => $n->type === 'password_changed');
    // tokens are single-use
    $this->postJson(api('auth/password/reset'), ['token' => $token, 'email' => 'reset@example.com', 'password' => 'Other-New-Pass2', 'password_confirmation' => 'Other-New-Pass2'])->assertStatus(422);
});

it('changes the password with the current one and keeps only this session', function () {
    $user = $this->customer();
    $other = $this->signIn($user);
    $token = $this->signIn($user);

    $this->postJson(api('auth/password/change'), ['current_password' => 'wrong', 'password' => 'Brand-New-Pass1', 'password_confirmation' => 'Brand-New-Pass1'], $this->bearer($token))
        ->assertStatus(422)->assertJsonPath('code', 'auth.current_password_invalid');
    $this->postJson(api('auth/password/change'), ['current_password' => 'Correct-Horse-9', 'password' => 'Correct-Horse-9', 'password_confirmation' => 'Correct-Horse-9'], $this->bearer($token))
        ->assertStatus(422)->assertJsonPath('code', 'auth.password_reused');
    $this->postJson(api('auth/password/change'), ['current_password' => 'Correct-Horse-9', 'password' => 'Brand-New-Pass1', 'password_confirmation' => 'Brand-New-Pass1'], $this->bearer($token))
        ->assertOk()->assertJsonPath('data.sessions_revoked', 1);

    $this->getJson(api('auth/me'), $this->bearer($other))->assertUnauthorized();
    $this->getJson(api('auth/me'), $this->bearer($token))->assertOk();
});

it('lets a social-only account set its first password without a current one', function () {
    $user = $this->customer(['has_password' => false]);
    $token = $user->createToken('t', ['customer', 'session'])->plainTextToken;

    $this->postJson(api('auth/password/change'), ['password' => 'Brand-New-Pass1', 'password_confirmation' => 'Brand-New-Pass1'], $this->bearer($token))->assertOk();
    expect($user->fresh()->has_password)->toBeTrue();
    Notification::assertSentTo($user, SecurityAlert::class, fn ($n) => $n->type === 'password_set');
});

it('enforces the password policy', function () {
    $this->postJson(api('auth/register'), ['name' => 'A', 'email' => 'p@example.com', 'password' => 'alllowercase1', 'accept_terms' => true])
        ->assertStatus(422)->assertJsonValidationErrors(['password']);
});

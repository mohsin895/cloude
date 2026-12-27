<?php

declare(strict_types=1);

use App\Core\Audit\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Notifications\SecurityAlert;
use App\Modules\Identity\Notifications\VerifyEmailAddress;
use App\Modules\Identity\Services\EmailVerificationLink;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;

beforeEach(fn () => Notification::fake());

it('registers a customer with an owned organisation, a session and a verification email', function () {
    $res = $this->postJson(api('auth/register'), [
        'name' => 'Rahim Uddin', 'email' => 'Rahim@Example.com', 'password' => 'Str0ng-Passw0rd!', 'company' => 'Rahim Traders', 'accept_terms' => true,
    ], $this->device());

    $res->assertCreated()
        ->assertJsonPath('data.user.email', 'rahim@example.com')
        ->assertJsonPath('data.user.email_verified', false)
        ->assertJsonPath('data.user.organizations.0.name', 'Rahim Traders')
        ->assertJsonPath('data.auth.abilities', ['customer', 'session']);

    $user = User::query()->where('email', 'rahim@example.com')->firstOrFail();
    expect($user->profile)->not->toBeNull()
        ->and($user->has_password)->toBeTrue()
        ->and(Hash::info($user->password)['algoName'])->toBe('argon2id')
        ->and($user->devices()->count())->toBe(1);
    Notification::assertSentTo($user, VerifyEmailAddress::class);
    Notification::assertNotSentTo($user, SecurityAlert::class); // first device is not "new" news
    expect(AuditLog::query()->where(['event' => 'user.created', 'auditable_id' => $user->id])->firstOrFail()->new_values['password'])->toBe('[redacted]');
});

it('validates registration input', function () {
    $this->customer(['email' => 'taken@example.com']);
    $this->postJson(api('auth/register'), ['name' => 'X', 'email' => 'TAKEN@example.com', 'password' => 'short'])
        ->assertStatus(422)->assertJsonValidationErrors(['email', 'password', 'accept_terms']);
});

it('verifies email with a signed link and rejects tampered or expired links', function () {
    $user = $this->customer();
    $params = EmailVerificationLink::parameters($user);

    $this->postJson(api('auth/email/verify'), ['signature' => str_repeat('0', 64)] + $params)->assertStatus(422);
    $this->postJson(api('auth/email/verify'), ['expires' => time() - 10] + $params)->assertStatus(422);
    $this->postJson(api('auth/email/verify'), $params)->assertOk()->assertJsonPath('data.email_verified', true);
    expect($user->fresh()->email_verified_at)->not->toBeNull();
});

it('resends the verification email only while unverified', function () {
    $user = $this->customer();
    $token = $this->signIn($user);
    $this->postJson(api('auth/email/resend'), [], $this->bearer($token))->assertStatus(202)->assertJsonPath('data.sent', true);
    Notification::assertSentTo($user, VerifyEmailAddress::class);
});

it('updates the profile', function () {
    $token = $this->signIn($this->customer());
    $this->patchJson(api('auth/me'), ['name' => 'New Name', 'timezone' => 'Asia/Dhaka', 'locale' => 'bn'], $this->bearer($token))
        ->assertOk()->assertJsonPath('data.name', 'New Name')->assertJsonPath('data.timezone', 'Asia/Dhaka');
    $this->patchJson(api('auth/me'), ['timezone' => 'Nowhere/City'], $this->bearer($token))->assertStatus(422);
});

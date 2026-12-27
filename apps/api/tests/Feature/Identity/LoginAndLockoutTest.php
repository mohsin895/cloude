<?php

declare(strict_types=1);

use App\Modules\Identity\Models\AccessToken;
use App\Modules\Identity\Notifications\SecurityAlert;
use App\Modules\Security\Models\LoginAttempt;
use App\Modules\Security\Models\SecurityEvent;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;

beforeEach(fn () => Notification::fake());

function failLogin($test, string $email, int $times = 1): void
{
    RateLimiter::for('auth', fn () => Limit::none()); // request limiter is tested separately
    foreach (range(1, $times) as $i) {
        $test->postJson(api('auth/login'), ['email' => $email, 'password' => 'wrong-password']);
    }
}

it('signs in, returns the profile and signs out', function () {
    $user = $this->customer(['email' => 'login@example.com']);
    $token = $this->signIn($user);

    $this->getJson(api('auth/me'), $this->bearer($token))->assertOk()->assertJsonPath('data.id', $user->id);
    $this->postJson(api('auth/logout'), [], $this->bearer($token))->assertNoContent();
    $this->getJson(api('auth/me'), $this->bearer($token))->assertUnauthorized()->assertJsonPath('code', 'auth.unauthenticated');
});

it('issues a one-day session by default and a 30-day session when remembered', function () {
    $user = $this->customer();
    $this->signIn($user);
    $this->signIn($user, remember: true);
    [$short, $long] = AccessToken::query()->orderBy('id')->get()->all();

    expect((int) round(now()->diffInHours($short->expires_at)))->toBe(24)
        ->and((int) round(now()->diffInDays($long->expires_at)))->toBe(30);
});

it('rejects wrong passwords, inactive accounts and password sign-in for social-only accounts', function () {
    $this->customer(['email' => 'wrong@example.com']);
    $this->postJson(api('auth/login'), ['email' => 'wrong@example.com', 'password' => 'nope'])->assertUnauthorized()->assertJsonPath('code', 'auth.invalid_credentials');

    $this->customer(['email' => 'sus@example.com', 'status' => 'suspended']);
    $this->postJson(api('auth/login'), ['email' => 'sus@example.com', 'password' => 'Correct-Horse-9'])->assertForbidden()->assertJsonPath('code', 'auth.account_inactive');

    $this->customer(['email' => 'social@example.com', 'has_password' => false]);
    $this->postJson(api('auth/login'), ['email' => 'social@example.com', 'password' => 'Correct-Horse-9'])->assertUnauthorized();
});

it('upgrades legacy bcrypt hashes to argon2id on sign-in', function () {
    $user = $this->customer();
    DB::table('users')->where('id', $user->id)->update(['password' => password_hash('Correct-Horse-9', PASSWORD_BCRYPT)]);

    $this->signIn($user->fresh());
    expect(Hash::info($user->fresh()->password)['algoName'])->toBe('argon2id');
});

it('locks an account after five failures, refuses even the right password, and notifies the owner', function () {
    $user = $this->customer(['email' => 'lock@example.com']);
    failLogin($this, 'lock@example.com', 5);

    expect($user->fresh()->locked_until)->not->toBeNull();
    $this->postJson(api('auth/login'), ['email' => 'lock@example.com', 'password' => 'Correct-Horse-9'])
        ->assertStatus(429)->assertJsonPath('code', 'auth.locked_out')->assertJsonStructure(['retry_after_seconds']);
    Notification::assertSentTo($user, SecurityAlert::class, fn ($n) => $n->type === 'account_locked' && $n->context['minutes'] === 15);
});

it('doubles the lockout for repeated lockouts within a day', function () {
    $user = $this->customer(['email' => 'repeat@example.com']);
    failLogin($this, 'repeat@example.com', 5);
    $user->forceFill(['locked_until' => now()->subSecond()])->save(); // first lock expires
    failLogin($this, 'repeat@example.com', 5);

    expect((int) round(now()->diffInMinutes($user->fresh()->locked_until)))->toBe(30);
});

it('treats unknown emails like real accounts so lockout reveals nothing', function () {
    failLogin($this, 'ghost@example.com', 5);
    $this->postJson(api('auth/login'), ['email' => 'ghost@example.com', 'password' => 'whatever'])->assertStatus(429)->assertJsonPath('code', 'auth.locked_out');
});

it('ends a lockout when the password is reset and when staff unlock the account', function () {
    $user = $this->customer(['email' => 'reset@example.com']);
    failLogin($this, 'reset@example.com', 5);
    $token = Password::broker('users')->createToken($user);

    $this->postJson(api('auth/password/reset'), ['token' => $token, 'email' => 'reset@example.com', 'password' => 'Brand-New-Pass1', 'password_confirmation' => 'Brand-New-Pass1'])->assertOk();
    expect($user->fresh()->locked_until)->toBeNull();

    failLogin($this, 'reset@example.com', 5);
    $support = $this->staffToken($this->staff('support'));
    $this->postJson(api("staff/customers/{$user->id}/unlock"), [], $this->bearer($support))->assertForbidden(); // RBAC: support cannot
    $admin = $this->staffToken($this->staff('super-admin'));
    $this->postJson(api("staff/customers/{$user->id}/unlock"), [], $this->bearer($admin))->assertOk();
    $this->postJson(api('auth/login'), ['email' => 'reset@example.com', 'password' => 'Brand-New-Pass1'])->assertOk();
});

it('rate limits sign-in requests per email', function () {
    foreach (range(1, 10) as $i) {
        $this->postJson(api('auth/login'), ['email' => 'flood@example.com', 'password' => 'x'], ['X-Site-Key' => 'test-site-key', 'X-Client-IP' => "203.0.113.{$i}"]);
    }
    $this->postJson(api('auth/login'), ['email' => 'flood@example.com', 'password' => 'x'], ['X-Site-Key' => 'test-site-key', 'X-Client-IP' => '203.0.113.99'])
        ->assertStatus(429)->assertJsonPath('code', 'rate_limited');
});

it('blocks an IP that sprays passwords across many accounts, everywhere, until staff unblock it', function () {
    foreach (range(1, 10) as $i) {
        failLogin($this, "victim{$i}@example.com");
    }
    expect(SecurityEvent::query()->where('type', 'security.ip_auto_blocked')->exists())->toBeTrue();
    $this->getJson(api('public/site'))->assertForbidden()->assertJsonPath('code', 'security.ip_blocked');

    // Staff from another network can lift it.
    $staff = $this->staff('super-admin');
    $other = ['X-Site-Key' => 'test-site-key', 'X-Client-IP' => '198.51.100.20'];
    $token = $this->staffToken($staff, $other);
    $blocks = $this->getJson(api('staff/security/ip-blocks'), $this->bearer($token, $other))->assertOk()->json('data');
    expect($blocks[0]['automatic'])->toBeTrue();
    $this->deleteJson(api('staff/security/ip-blocks/'.$blocks[0]['id']), [], $this->bearer($token, $other))->assertNoContent();
    $this->getJson(api('public/site'))->assertOk();
});

it('records every attempt in the login history', function () {
    $user = $this->customer(['email' => 'hist@example.com']);
    failLogin($this, 'hist@example.com');
    $token = $this->signIn($user, ['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/130.0 Safari/537.36']);

    $history = $this->getJson(api('auth/login-history'), $this->bearer($token))->assertOk()->json('data');
    expect($history)->toHaveCount(2)
        ->and($history[0]['succeeded'])->toBeTrue()->and($history[0]['device'])->toBe('Chrome on Windows')
        ->and($history[1]['reason'])->toBe('invalid_credentials');
    expect(LoginAttempt::query()->count())->toBe(2);
});

it('does not share one rate-limit bucket between requests that carry no email', function () {
    // Regression: MFA steps and invitation previews have no email field; they must not all fall into one global bucket.
    foreach (range(1, 12) as $i) {
        $this->postJson(api('auth/login/mfa'), ['challenge_token' => 'x', 'code' => '123456'], ['X-Site-Key' => 'test-site-key', 'X-Client-IP' => "198.51.100.{$i}"])
            ->assertStatus(401);
    }
});

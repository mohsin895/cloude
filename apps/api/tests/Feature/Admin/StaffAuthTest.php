<?php

declare(strict_types=1);

use App\Modules\Identity\Models\AccessToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use PragmaRX\Google2FA\Google2FA;

beforeEach(fn () => Notification::fake());

it('gives staff without MFA only a 15-minute enrolment token, then requires MFA at sign-in', function () {
    $staff = $this->staff('support', ['email' => 'agent@nelsis.test'], mfa: false);

    $auth = $this->postJson(api('staff/auth/login'), ['email' => 'agent@nelsis.test', 'password' => 'Correct-Horse-9'])
        ->assertOk()->assertJsonPath('data.mfa_enrollment_required', true)->assertJsonPath('data.auth.abilities', ['staff:mfa-setup'])->json('data.auth');
    expect((int) round(now()->diffInMinutes(AccessToken::query()->find($auth['session_id'])->expires_at)))->toBe(15);

    $this->getJson(api('staff/auth/me'), $this->bearer($auth['token']))->assertForbidden();
    $secret = $this->postJson(api('staff/auth/mfa/setup'), [], $this->bearer($auth['token']))->assertOk()->json('data.secret');
    $this->postJson(api('staff/auth/mfa/confirm'), ['code' => (new Google2FA)->getCurrentOtp($secret)], $this->bearer($auth['token']))->assertOk();
    // the enrolment token is spent; the next sign-in asks for a code
    $this->postJson(api('staff/auth/mfa/setup'), [], $this->bearer($auth['token']))->assertUnauthorized();
    $this->postJson(api('staff/auth/login'), ['email' => 'agent@nelsis.test', 'password' => 'Correct-Horse-9'])->assertJsonPath('data.mfa_required', true);
});

it('signs staff in with MFA, exposes permissions and uses short sessions', function () {
    $staff = $this->staff('billing');
    $token = $this->staffToken($staff);

    $me = $this->getJson(api('staff/auth/me'), $this->bearer($token))->assertOk();
    expect($me->json('data.permissions'))->toContain('refunds.approve')->not->toContain('staff.manage');
    expect((int) round(now()->diffInHours(AccessToken::query()->latest('id')->first()->expires_at)))->toBe(12);
});

it('ends idle staff sessions after an hour', function () {
    $token = $this->staffToken($this->staff());
    AccessToken::query()->update(['last_used_at' => now()->subMinutes(61)]);
    $this->getJson(api('staff/auth/me'), $this->bearer($token))->assertUnauthorized();
});

it('keeps customer and staff credentials apart', function () {
    $customer = $this->customer(['email' => 'c@example.com']);
    $token = $this->signIn($customer);
    $this->getJson(api('staff/auth/me'), $this->bearer($token))->assertForbidden()->assertJsonPath('code', 'auth.forbidden');
    $this->postJson(api('staff/auth/login'), ['email' => 'c@example.com', 'password' => 'Correct-Horse-9'])->assertUnauthorized();

    $staffToken = $this->staffToken($this->staff());
    $this->getJson(api('auth/me'), $this->bearer($staffToken))->assertForbidden();
});

it('applies the global staff IP allowlist to every staff endpoint, sign-in included', function () {
    config(['nelsis.security.staff_allowed_ips' => ['10.0.0.0/8']]);
    $staff = $this->staff();
    $this->postJson(api('staff/auth/login'), ['email' => $staff->email, 'password' => 'Correct-Horse-9'])->assertForbidden()->assertJsonPath('code', 'auth.ip_not_allowed');

    $office = ['X-Site-Key' => 'test-site-key', 'X-Client-IP' => '10.1.2.3'];
    $token = $this->staffToken($staff, $office);
    $this->getJson(api('staff/auth/me'), $this->bearer($token, $office))->assertOk();
    $this->getJson(api('staff/auth/me'), $this->bearer($token))->assertForbidden();
    // customers are unaffected
    $this->postJson(api('auth/login'), ['email' => $this->customer()->email, 'password' => 'Correct-Horse-9'])->assertOk();
});

it('applies a staff member’s own IP allowlist', function () {
    $staff = $this->staff('super-admin', ['allowed_ips' => ['192.0.2.0/24']]);
    $this->postJson(api('staff/auth/login'), ['email' => $staff->email, 'password' => 'Correct-Horse-9'])->assertForbidden()->assertJsonPath('code', 'auth.ip_not_allowed');
    $this->staffToken($staff, ['X-Site-Key' => 'test-site-key', 'X-Client-IP' => '192.0.2.10']);
});

it('does not allow staff to disable MFA, and lets them manage their own sessions', function () {
    $staff = $this->staff();
    $other = $this->staffToken($staff);
    Cache::flush();
    $token = $this->staffToken($staff);

    $this->postJson(api('auth/mfa/disable'), ['password' => 'Correct-Horse-9', 'code' => '123456'], $this->bearer($token))->assertForbidden();
    expect($this->getJson(api('staff/auth/sessions'), $this->bearer($token))->assertOk()->json('data'))->toHaveCount(2);
    $this->deleteJson(api('staff/auth/sessions'), [], $this->bearer($token))->assertOk()->assertJsonPath('data.revoked', 1);
    $this->getJson(api('staff/auth/me'), $this->bearer($other))->assertUnauthorized();
});

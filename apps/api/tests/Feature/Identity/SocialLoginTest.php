<?php

declare(strict_types=1);

use App\Modules\Identity\Models\SocialAccount;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Notifications\SecurityAlert;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Laravel\Socialite\Two\User as SocialiteUser;

beforeEach(function () {
    Notification::fake();
    config(['services.google' => ['client_id' => 'test-client', 'client_secret' => 'test-secret', 'redirect' => 'http://localhost:3000/auth/social/google/callback']]);
});

function providerReturns(array $identity): void
{
    $user = (new SocialiteUser)->setRaw($identity['raw'] ?? [])->map($identity);
    $provider = Mockery::mock(GoogleProvider::class);
    $provider->shouldReceive('stateless')->andReturnSelf();
    $provider->shouldReceive('user')->andReturn($user);
    Socialite::shouldReceive('driver')->with('google')->andReturn($provider);
}

function state(string $intent = 'login', ?string $userId = null): string
{
    $state = Str::random(40);
    Cache::put('social:state:'.$state, ['provider' => 'google', 'intent' => $intent, 'user_id' => $userId], 600);

    return $state;
}

it('offers only configured providers', function () {
    $this->getJson(api('auth/social/providers'))->assertOk()->assertJsonPath('data', [['id' => 'google', 'name' => 'Google']]);
    $this->postJson(api('auth/social/github/start'))->assertNotFound()->assertJsonPath('code', 'social.provider_unavailable');
});

it('builds the provider authorisation URL with server-side state', function () {
    $url = $this->postJson(api('auth/social/google/start'))->assertOk()->json('data.authorization_url');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

    expect($url)->toStartWith('https://accounts.google.com/')->and($q['client_id'])->toBe('test-client')->and(Cache::get('social:state:'.$q['state']))->not->toBeNull();
});

it('creates a verified account for a new identity', function () {
    providerReturns(['id' => 'g-1', 'name' => 'Nadia Rahman', 'email' => 'Nadia@Gmail.com', 'raw' => ['email_verified' => true]]);

    $this->postJson(api('auth/social/google/callback'), ['code' => 'abc', 'state' => state()])
        ->assertOk()->assertJsonPath('data.created', true)->assertJsonPath('data.mfa_required', false)->assertJsonStructure(['data' => ['auth' => ['token']]]);
    $user = User::query()->where('email', 'nadia@gmail.com')->firstOrFail();
    expect($user->has_password)->toBeFalse()->and($user->email_verified_at)->not->toBeNull()->and($user->organizations()->count())->toBe(1);
});

it('signs in to the linked account and still requires MFA', function () {
    $user = $this->customer(['mfa_secret' => 'JBSWY3DPEHPK3PXP', 'mfa_enabled_at' => now()]);
    SocialAccount::query()->create(['user_id' => $user->id, 'provider' => 'google', 'provider_user_id' => 'g-2', 'email' => $user->email, 'email_verified' => true]);
    providerReturns(['id' => 'g-2', 'email' => $user->email, 'raw' => ['email_verified' => true]]);

    $this->postJson(api('auth/social/google/callback'), ['code' => 'abc', 'state' => state()])->assertOk()->assertJsonPath('data.mfa_required', true);
});

it('never links an existing account automatically', function () {
    $this->customer(['email' => 'owner@example.com']);
    providerReturns(['id' => 'g-3', 'email' => 'owner@example.com', 'raw' => ['email_verified' => true]]);

    $this->postJson(api('auth/social/google/callback'), ['code' => 'abc', 'state' => state()])->assertStatus(409)->assertJsonPath('code', 'social.account_exists');
    expect(SocialAccount::query()->count())->toBe(0);
});

it('refuses identities without a verified email and reused or forged state', function () {
    providerReturns(['id' => 'g-4', 'email' => 'x@example.com', 'raw' => ['email_verified' => false]]);
    $this->postJson(api('auth/social/google/callback'), ['code' => 'abc', 'state' => state()])->assertStatus(422)->assertJsonPath('code', 'social.email_unverified');
    $this->postJson(api('auth/social/google/callback'), ['code' => 'abc', 'state' => str_repeat('x', 40)])->assertStatus(422)->assertJsonPath('code', 'social.state_invalid');
});

it('accepts each state only once', function () {
    $s = state();
    providerReturns(['id' => 'g-5', 'email' => 'y@example.com', 'raw' => ['email_verified' => true]]);
    $this->postJson(api('auth/social/google/callback'), ['code' => 'abc', 'state' => $s])->assertOk();
    $this->postJson(api('auth/social/google/callback'), ['code' => 'abc', 'state' => $s])->assertStatus(422);
});

it('links and unlinks a provider from the security settings', function () {
    $user = $this->customer();
    $token = $this->signIn($user);
    $this->postJson(api('auth/social/google/link'), [], $this->bearer($token))->assertOk();

    providerReturns(['id' => 'g-6', 'email' => 'any@gmail.com', 'raw' => ['email_verified' => true]]);
    $this->postJson(api('auth/social/google/callback'), ['code' => 'abc', 'state' => state('link', $user->id)])->assertOk()->assertJsonPath('data.linked', true);
    Notification::assertSentTo($user, SecurityAlert::class, fn ($n) => $n->type === 'social_linked');

    $account = $this->getJson(api('auth/social-accounts'), $this->bearer($token))->assertOk()->json('data.linked.0.id');
    $this->deleteJson(api("auth/social-accounts/{$account}"), [], $this->bearer($token))->assertNoContent();
    Notification::assertSentTo($user, SecurityAlert::class, fn ($n) => $n->type === 'social_unlinked');
});

it('keeps at least one way to sign in', function () {
    $user = $this->customer(['has_password' => false]);
    $account = SocialAccount::query()->create(['user_id' => $user->id, 'provider' => 'google', 'provider_user_id' => 'g-7', 'email_verified' => true]);
    $token = $user->createToken('t', ['customer', 'session'])->plainTextToken;

    $this->deleteJson(api("auth/social-accounts/{$account->id}"), [], $this->bearer($token))->assertStatus(409)->assertJsonPath('code', 'social.last_sign_in_method');
});

it('does not let one Google identity attach to two accounts', function () {
    $owner = $this->customer();
    SocialAccount::query()->create(['user_id' => $owner->id, 'provider' => 'google', 'provider_user_id' => 'g-8', 'email_verified' => true]);
    $other = $this->customer();
    providerReturns(['id' => 'g-8', 'email' => 'a@b.c', 'raw' => ['email_verified' => true]]);

    $this->postJson(api('auth/social/google/callback'), ['code' => 'abc', 'state' => state('link', $other->id)])->assertStatus(409)->assertJsonPath('code', 'social.already_linked');
});

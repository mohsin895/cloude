<?php

declare(strict_types=1);

use App\Modules\Identity\Models\AccessToken;
use App\Modules\Identity\Notifications\SecurityAlert;
use Illuminate\Support\Facades\Notification;

beforeEach(fn () => Notification::fake());

const CHROME = ['User-Agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) AppleWebKit/537.36 Chrome/131.0 Safari/537.36'];
const FIREFOX = ['User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0'];

it('lists sessions with device details and marks the current one', function () {
    $user = $this->customer();
    $this->signIn($user, CHROME + $this->device('device-chromexxxxxxxxxxxxxxxxxxxxxxxxxxxxxx'));
    $token = $this->signIn($user, FIREFOX + $this->device('device-firefoxxxxxxxxxxxxxxxxxxxxxxxxxxxxx'));

    $sessions = collect($this->getJson(api('auth/sessions'), $this->bearer($token))->assertOk()->json('data'));
    expect($sessions)->toHaveCount(2)
        ->and($sessions->firstWhere('current', true)['label'])->toBe('Firefox on Linux')
        ->and($sessions->firstWhere('current', false)['label'])->toBe('Chrome on macOS')
        ->and($sessions->first()['auth_method'])->toBe('password');
});

it('revokes a single session, all other sessions, but not the current one via revoke', function () {
    $user = $this->customer();
    $a = $this->signIn($user);
    $b = $this->signIn($user);
    $c = $this->signIn($user);
    $current = AccessToken::query()->orderByDesc('id')->first();
    $first = AccessToken::query()->orderBy('id')->first();

    $this->deleteJson(api("auth/sessions/{$current->id}"), [], $this->bearer($c))->assertStatus(422);
    $this->deleteJson(api("auth/sessions/{$first->id}"), [], $this->bearer($c))->assertNoContent();
    $this->getJson(api('auth/me'), $this->bearer($a))->assertUnauthorized();

    $this->deleteJson(api('auth/sessions'), [], $this->bearer($c))->assertOk()->assertJsonPath('data.revoked', 1);
    $this->getJson(api('auth/me'), $this->bearer($b))->assertUnauthorized();
    $this->getJson(api('auth/me'), $this->bearer($c))->assertOk();
    Notification::assertSentTo($user, SecurityAlert::class, fn ($n) => $n->type === 'sessions_revoked');
});

it('cannot revoke another person’s session', function () {
    $alice = $this->customer();
    $this->signIn($this->customer());
    $bobSession = AccessToken::query()->orderByDesc('id')->first();
    $this->deleteJson(api("auth/sessions/{$bobSession->id}"), [], $this->bearer($this->signIn($alice)))->assertNotFound();
});

it('expires idle sessions and sessions past their lifetime', function () {
    $user = $this->customer();
    $token = $this->signIn($user);
    AccessToken::query()->update(['last_used_at' => now()->subDays(15)]);
    $this->getJson(api('auth/me'), $this->bearer($token))->assertUnauthorized();

    $token = $this->signIn($user);
    AccessToken::query()->orderByDesc('id')->limit(1)->update(['expires_at' => now()->subMinute()]);
    $this->getJson(api('auth/me'), $this->bearer($token))->assertUnauthorized();
});

it('alerts on sign-in from a new device but not from a known one', function () {
    $user = $this->customer();
    $this->signIn($user, CHROME + $this->device());
    Notification::assertSentToTimes($user, SecurityAlert::class, 1);
    $this->signIn($user, CHROME + $this->device());
    Notification::assertSentToTimes($user, SecurityAlert::class, 1);
    $this->signIn($user, FIREFOX + $this->device('device-newxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx'));
    Notification::assertSentTo($user, SecurityAlert::class, fn ($n) => $n->type === 'new_device' && $n->context['device'] === 'Firefox on Linux');
});

it('lists, renames and removes devices; removing one signs it out', function () {
    $user = $this->customer();
    $other = $this->signIn($user, FIREFOX + $this->device('device-otherxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx'));
    $token = $this->signIn($user, CHROME + $this->device());
    $headers = $this->device();

    $devices = collect($this->getJson(api('auth/devices'), $this->bearer($token, $headers))->assertOk()->json('data'));
    $mine = $devices->firstWhere('current', true);
    $theirs = $devices->firstWhere('current', false);
    expect($devices)->toHaveCount(2)->and($theirs['active_sessions'])->toBe(1);

    $this->patchJson(api("auth/devices/{$mine['id']}"), ['label' => 'Work laptop'], $this->bearer($token, $headers))->assertOk()->assertJsonPath('data.label', 'Work laptop');
    $this->deleteJson(api("auth/devices/{$mine['id']}"), [], $this->bearer($token, $headers))->assertStatus(422);
    $this->deleteJson(api("auth/devices/{$theirs['id']}"), [], $this->bearer($token, $headers))->assertOk()->assertJsonPath('data.sessions_revoked', 1);
    $this->getJson(api('auth/me'), $this->bearer($other))->assertUnauthorized();
    // A forgotten device counts as new again next time.
    $this->signIn($user, FIREFOX + $this->device('device-otherxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx'));
    Notification::assertSentTo($user, SecurityAlert::class, fn ($n) => $n->type === 'new_device');
});

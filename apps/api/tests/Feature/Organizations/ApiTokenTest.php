<?php

declare(strict_types=1);

use App\Modules\Companies\Services\OrganizationService;
use App\Modules\Identity\Models\AccessToken;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;

beforeEach(function () {
    Notification::fake();
    RateLimiter::for('auth', fn () => Limit::none());
});

it('creates organisation-scoped API tokens limited to the creator’s permissions', function () {
    [$owner, $org] = $this->owner();
    $session = $this->signIn($owner);

    $res = $this->postJson(api("organizations/{$org->id}/api-tokens"), ['name' => 'CI', 'scopes' => ['services.view', 'org.view'], 'expires_in_days' => 30], $this->bearer($session))
        ->assertCreated()->assertJsonPath('data.scopes', ['services.view', 'org.view']);
    expect($res->json('data.token'))->toStartWith($res->json('data.id').'|ncl_api_');

    $this->postJson(api("organizations/{$org->id}/api-tokens"), ['name' => 'Bad', 'scopes' => ['members.manage'], 'expires_in_days' => 30], $this->bearer($session))
        ->assertForbidden()->assertJsonPath('code', 'organization.scope_not_allowed');
    $this->postJson(api("organizations/{$org->id}/api-tokens"), ['name' => 'Forever', 'scopes' => ['org.view'], 'expires_in_days' => 9999], $this->bearer($session))->assertStatus(422);

    $billing = $this->addMember($org, 'billing');
    $this->postJson(api("organizations/{$org->id}/api-tokens"), ['name' => 'x', 'scopes' => ['org.view'], 'expires_in_days' => 30], $this->bearer($this->signIn($billing)))->assertForbidden();
});

it('confines an API token to its organisation and scopes, and away from account settings', function () {
    [$owner, $org] = $this->owner();
    [, $otherOrg] = $this->owner();
    $second = app(OrganizationService::class)->create($owner, ['name' => 'Second']);
    $token = $this->postJson(api("organizations/{$org->id}/api-tokens"), ['name' => 'CI', 'scopes' => ['org.view'], 'expires_in_days' => 30], $this->bearer($this->signIn($owner)))->json('data.token');

    $this->getJson(api("organizations/{$org->id}"), $this->bearer($token))->assertOk()->assertJsonPath('data.permissions', ['org.view']);
    $this->getJson(api("organizations/{$org->id}/members"), $this->bearer($token))->assertForbidden(); // members.view not in scope
    $this->getJson(api("organizations/{$second->id}"), $this->bearer($token))->assertForbidden()->assertJsonPath('code', 'auth.token_scope');
    $this->getJson(api("organizations/{$otherOrg->id}"), $this->bearer($token))->assertForbidden();
    $this->getJson(api('organizations'), $this->bearer($token))->assertOk()->assertJsonCount(1, 'data');
    $this->getJson(api('auth/me'), $this->bearer($token))->assertForbidden();
    $this->getJson(api("organizations/{$org->id}/api-tokens"), $this->bearer($token))->assertForbidden();
});

it('stops tokens when they expire, are revoked, or their creator leaves', function () {
    [$owner, $org] = $this->owner();
    $admin = $this->addMember($org, 'admin');
    $adminSession = $this->signIn($admin);
    $create = fn () => $this->postJson(api("organizations/{$org->id}/api-tokens"), ['name' => 'CI', 'scopes' => ['org.view'], 'expires_in_days' => 1], $this->bearer($adminSession))->json('data');

    $t1 = $create();
    $this->deleteJson(api("organizations/{$org->id}/api-tokens/{$t1['id']}"), [], $this->bearer($this->signIn($owner)))->assertNoContent();
    $this->getJson(api("organizations/{$org->id}"), $this->bearer($t1['token']))->assertUnauthorized();

    $t2 = $create();
    AccessToken::query()->whereKey($t2['id'])->update(['expires_at' => now()->subMinute()]);
    $this->getJson(api("organizations/{$org->id}"), $this->bearer($t2['token']))->assertUnauthorized();

    $t3 = $create();
    $this->postJson(api("organizations/{$org->id}/leave"), [], $this->bearer($adminSession))->assertNoContent();
    $this->getJson(api("organizations/{$org->id}"), $this->bearer($t3['token']))->assertUnauthorized();
});

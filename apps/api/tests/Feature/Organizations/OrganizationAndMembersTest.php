<?php

declare(strict_types=1);

use App\Modules\Companies\Models\OrganizationMember;
use App\Modules\Identity\Notifications\SecurityAlert;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;

beforeEach(function () {
    Notification::fake();
    RateLimiter::for('auth', fn () => Limit::none());
});

function memberId($org, $user): string
{
    return OrganizationMember::query()->where(['organization_id' => $org->id, 'user_id' => $user->id])->value('id');
}

it('creates organisations and lists only the caller’s memberships', function () {
    [$owner, $org] = $this->owner();
    $this->owner(); // someone else's organisation
    $token = $this->signIn($owner);

    $id = $this->postJson(api('organizations'), ['name' => 'Second Co', 'default_currency' => 'USD'], $this->bearer($token))->assertCreated()->assertJsonPath('data.role', 'owner')->json('data.id');
    $orgs = collect($this->getJson(api('organizations'), $this->bearer($token))->assertOk()->json('data'));
    expect($orgs->pluck('id')->sort()->values()->all())->toBe(collect([$org->id, $id])->sort()->values()->all());
});

it('hides organisations from non-members and enforces role permissions', function () {
    [$owner, $org] = $this->owner();
    $billing = $this->addMember($org, 'billing');
    $outsider = $this->customer();

    $this->getJson(api("organizations/{$org->id}"), $this->bearer($this->signIn($outsider)))->assertNotFound()->assertJsonPath('code', 'organization.not_found');

    $billingToken = $this->signIn($billing);
    $this->getJson(api("organizations/{$org->id}"), $this->bearer($billingToken))->assertOk()->assertJsonPath('data.role', 'billing')
        ->assertJsonPath('data.permissions', fn ($p) => in_array('billing.manage', $p, true) && ! in_array('members.manage', $p, true));
    $this->patchJson(api("organizations/{$org->id}"), ['name' => 'Renamed'], $this->bearer($billingToken))->assertForbidden()->assertJsonPath('code', 'organization.permission_denied');
    $this->patchJson(api("organizations/{$org->id}"), ['name' => 'Renamed'], $this->bearer($this->signIn($owner)))->assertOk()->assertJsonPath('data.name', 'Renamed');
});

it('applies the role hierarchy to role changes and removals', function () {
    [$owner, $org] = $this->owner();
    $admin = $this->addMember($org, 'admin');
    $otherAdmin = $this->addMember($org, 'admin');
    $tech = $this->addMember($org, 'technical');
    $adminToken = $this->signIn($admin);

    $this->patchJson(api("organizations/{$org->id}/members/".memberId($org, $tech)), ['role' => 'billing'], $this->bearer($adminToken))->assertOk();
    $this->patchJson(api("organizations/{$org->id}/members/".memberId($org, $otherAdmin)), ['role' => 'billing'], $this->bearer($adminToken))->assertForbidden();
    $this->patchJson(api("organizations/{$org->id}/members/".memberId($org, $tech)), ['role' => 'admin'], $this->bearer($adminToken))->assertForbidden();
    $this->patchJson(api("organizations/{$org->id}/members/".memberId($org, $tech)), ['role' => 'owner'], $this->bearer($adminToken))->assertStatus(422);
    $this->deleteJson(api("organizations/{$org->id}/members/".memberId($org, $owner)), [], $this->bearer($adminToken))->assertForbidden()->assertJsonPath('code', 'organization.cannot_remove_owner');
    $this->patchJson(api("organizations/{$org->id}/members/".memberId($org, $admin)), ['role' => 'billing'], $this->bearer($adminToken))->assertForbidden()->assertJsonPath('code', 'organization.cannot_change_self');

    $ownerToken = $this->signIn($owner);
    $this->patchJson(api("organizations/{$org->id}/members/".memberId($org, $otherAdmin)), ['role' => 'technical'], $this->bearer($ownerToken))->assertOk();
    $this->deleteJson(api("organizations/{$org->id}/members/".memberId($org, $otherAdmin)), [], $this->bearer($ownerToken))->assertNoContent();
    $this->getJson(api("organizations/{$org->id}"), $this->bearer($this->signIn($otherAdmin)))->assertNotFound();
});

it('lets members leave, but not the owner', function () {
    [$owner, $org] = $this->owner();
    $tech = $this->addMember($org, 'technical');
    $this->postJson(api("organizations/{$org->id}/leave"), [], $this->bearer($this->signIn($owner)))->assertForbidden()->assertJsonPath('code', 'organization.owner_cannot_leave');
    $this->postJson(api("organizations/{$org->id}/leave"), [], $this->bearer($this->signIn($tech)))->assertNoContent();
});

it('transfers ownership with re-authentication and notifies both people', function () {
    [$owner, $org] = $this->owner();
    $admin = $this->addMember($org, 'admin');
    $token = $this->signIn($owner);
    $adminMember = memberId($org, $admin);

    $this->postJson(api("organizations/{$org->id}/transfer-ownership"), ['member_id' => $adminMember, 'password' => 'wrong'], $this->bearer($token))->assertStatus(422);
    $this->postJson(api("organizations/{$org->id}/transfer-ownership"), ['member_id' => $adminMember, 'password' => 'Correct-Horse-9'], $this->bearer($token))->assertOk();

    expect($org->fresh()->owner_id)->toBe($admin->id);
    $this->getJson(api("organizations/{$org->id}"), $this->bearer($token))->assertJsonPath('data.role', 'admin');
    Notification::assertSentTo([$owner, $admin], SecurityAlert::class, fn ($n) => $n->type === 'ownership_transferred');
    // the former owner can no longer transfer
    $this->postJson(api("organizations/{$org->id}/transfer-ownership"), ['member_id' => $adminMember, 'password' => 'Correct-Horse-9'], $this->bearer($token))->assertForbidden();
});

it('publishes the role catalogue', function () {
    $this->getJson(api('organizations/roles'), $this->bearer($this->signIn($this->customer())))->assertOk()
        ->assertJsonPath('data.roles.0.slug', 'owner')->assertJsonPath('data.roles.0.assignable', false);
});

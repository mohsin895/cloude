<?php

declare(strict_types=1);

use App\Core\Audit\AuditLog;
use App\Modules\Identity\Models\Permission;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Identity\Notifications\SecurityAlert;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Notification;

beforeEach(fn () => Notification::fake());

function roleId(string $slug): string
{
    return Role::query()->where(['guard' => 'staff', 'slug' => $slug])->value('id');
}

it('enforces permissions on admin endpoints (RBAC)', function () {
    $support = $this->staffToken($this->staff('support'));
    $this->getJson(api('staff/users'), $this->bearer($support))->assertForbidden()->assertJsonPath('code', 'auth.permission_denied');
    $this->getJson(api('staff/activity'), $this->bearer($support))->assertForbidden();
    $this->getJson(api('staff/roles'), $this->bearer($support))->assertForbidden();

    $readOnly = $this->staffToken($this->staff('read-only'));
    $this->getJson(api('staff/security/events'), $this->bearer($readOnly))->assertForbidden();
});

it('creates staff who set their own password through an emailed link', function () {
    $admin = $this->staffToken($this->staff());
    $res = $this->postJson(api('staff/users'), ['name' => 'New Agent', 'email' => 'New@Nelsis.test', 'role_ids' => [roleId('support')]], $this->bearer($admin))
        ->assertCreated()->assertJsonPath('data.password_set', false)->assertJsonPath('data.roles.0.slug', 'support');

    $staff = StaffUser::query()->findOrFail($res->json('data.id'));
    Notification::assertSentTo($staff, ResetPassword::class, function (ResetPassword $n) use ($staff) {
        expect($n->toMail($staff)->actionUrl)->toContain('/admin/reset-password?token=');

        return true;
    });
    $this->postJson(api('staff/auth/login'), ['email' => 'new@nelsis.test', 'password' => 'anything'])->assertUnauthorized();
});

it('only lets a super-admin grant super-admin and protects the last super-admin', function () {
    $staffManager = Role::query()->create(['guard' => 'staff', 'slug' => 'staff-manager', 'name' => 'Staff manager']);
    $staffManager->permissions()->sync(Permission::query()->where('name', 'staff.manage')->pluck('id'));
    $manager = $this->staff('staff-manager');
    $managerToken = $this->staffToken($manager);
    $target = $this->staff('support');

    $this->patchJson(api("staff/users/{$target->id}"), ['role_ids' => [roleId('super-admin')]], $this->bearer($managerToken))
        ->assertForbidden()->assertJsonPath('code', 'staff.cannot_grant_super_admin');

    $super = $this->staff('super-admin');
    $superToken = $this->staffToken($super);
    $this->patchJson(api("staff/users/{$super->id}"), ['role_ids' => [roleId('support')]], $this->bearer($superToken))->assertForbidden()->assertJsonPath('code', 'staff.cannot_modify_self');

    $other = $this->staff('super-admin');
    $this->patchJson(api("staff/users/{$other->id}"), ['status' => 'suspended'], $this->bearer($superToken))->assertOk();
    $this->patchJson(api("staff/users/{$super->id}"), ['role_ids' => [roleId('support')]], $this->bearer($this->staffToken($this->staff('staff-manager'))))
        ->assertStatus(409)->assertJsonPath('code', 'staff.last_super_admin');
});

it('suspending staff ends their sessions and blocks sign-in', function () {
    $admin = $this->staffToken($this->staff());
    $victim = $this->staff('support');
    $victimToken = $this->staffToken($victim);

    $this->patchJson(api("staff/users/{$victim->id}"), ['status' => 'suspended'], $this->bearer($admin))->assertOk();
    $this->getJson(api('staff/auth/me'), $this->bearer($victimToken))->assertUnauthorized();
    $this->postJson(api('staff/auth/login'), ['email' => $victim->email, 'password' => 'Correct-Horse-9'])->assertForbidden();
});

it('revokes another staff member’s sessions and resets their MFA', function () {
    $admin = $this->staffToken($this->staff());
    $agent = $this->staff('support');
    $agentToken = $this->staffToken($agent);

    $this->deleteJson(api("staff/users/{$agent->id}/sessions"), [], $this->bearer($admin))->assertOk()->assertJsonPath('data.revoked', 1);
    $this->getJson(api('staff/auth/me'), $this->bearer($agentToken))->assertUnauthorized();

    $this->postJson(api("staff/users/{$agent->id}/reset-mfa"), [], $this->bearer($admin))->assertOk();
    expect($agent->fresh()->hasMfaEnabled())->toBeFalse();
    Notification::assertSentTo($agent, SecurityAlert::class, fn ($n) => $n->type === 'mfa_reset');
});

it('manages roles and keeps the super-admin role complete', function () {
    $admin = $this->staffToken($this->staff());
    $id = $this->postJson(api('staff/roles'), ['slug' => 'auditor', 'name' => 'Auditor', 'permissions' => ['audit.view', 'security.view']], $this->bearer($admin))->assertCreated()->json('data.id');

    $this->patchJson(api("staff/roles/{$id}"), ['permissions' => ['audit.view']], $this->bearer($admin))->assertOk();
    $this->patchJson(api('staff/roles/'.roleId('super-admin')), ['permissions' => ['audit.view']], $this->bearer($admin))->assertStatus(409);
    $this->deleteJson(api('staff/roles/'.roleId('support')), [], $this->bearer($admin))->assertStatus(409);
    $this->deleteJson(api("staff/roles/{$id}"), [], $this->bearer($admin))->assertNoContent();
    expect(AuditLog::query()->where('event', 'role.permissions_changed')->count())->toBe(2);
});

it('records staff activity and shows it in the activity log', function () {
    $super = $this->staff();
    $admin = $this->staffToken($super);
    $this->postJson(api('staff/roles'), ['slug' => 'temp', 'name' => 'Temp', 'permissions' => ['audit.view']], $this->bearer($admin))->assertCreated();

    $log = collect($this->getJson(api('staff/activity?event=staff.request'), $this->bearer($admin))->assertOk()->json('data'));
    expect($log->first())->toMatchArray(['event' => 'staff.request', 'staff_id' => $super->id, 'staff_name' => $super->name])
        ->and($log->first()['context'])->toMatchArray(['method' => 'POST', 'route' => 'api.v1.staff.roles.store', 'status' => 201]);
});

it('lets authorised staff see and revoke a customer’s sessions', function () {
    $customer = $this->customer();
    $customerToken = $this->signIn($customer);
    $admin = $this->staffToken($this->staff());

    $this->getJson(api("staff/customers/{$customer->id}/sessions"), $this->bearer($admin))->assertOk()->assertJsonCount(1, 'data.sessions');
    $this->deleteJson(api("staff/customers/{$customer->id}/sessions"), [], $this->bearer($admin))->assertOk()->assertJsonPath('data.revoked', 1);
    $this->getJson(api('auth/me'), $this->bearer($customerToken))->assertUnauthorized();
});

it('lets staff block an IP range but not their own address', function () {
    $admin = $this->staffToken($this->staff());
    $this->postJson(api('staff/security/ip-blocks'), ['cidr' => '127.0.0.0/8', 'reason' => 'oops'], $this->bearer($admin))->assertStatus(422)->assertJsonPath('code', 'security.block_self');
    $this->postJson(api('staff/security/ip-blocks'), ['cidr' => '203.0.113.0/24', 'reason' => 'abuse'], $this->bearer($admin))->assertCreated();
    $this->getJson(api('public/site'), ['X-Site-Key' => 'test-site-key', 'X-Client-IP' => '203.0.113.99'])->assertForbidden();
});

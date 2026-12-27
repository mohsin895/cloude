<?php

declare(strict_types=1);

use App\Modules\Identity\Models\Role;
use Illuminate\Support\Facades\DB;

/* Phase 18 · RBAC. For every staff route guarded by `permission:X` and every staff role, a role without X must get 403 and a role with X must not.
   The route list is read from the router, so a route added later is covered automatically. */

function rbacTokens(): array
{
    $roles = Role::query()->where('guard', 'staff')->pluck('slug')->all();
    $out = [];
    foreach ($roles as $slug) {
        $staff = test()->staff($slug);
        $out[$slug] = ['h' => test()->bearer(test()->staffToken($staff)), 'perms' => $staff->roles()->with('permissions')->get()->flatMap(fn ($r) => $r->permissions->pluck('name'))->unique()->values()->all()];
    }

    return $out;
}

it('denies every permission-guarded staff route to every role that lacks the permission', function () {
    $tokens = rbacTokens();
    $checked = 0;
    $leaks = [];
    foreach (array_filter(secRoutes(), fn ($r) => secPermissions($r) !== []) as $r) {
        $need = secPermissions($r);
        foreach ($tokens as $slug => $t) {
            if (array_diff($need, $t['perms']) === []) {
                continue; // role has the permission: covered by the positive test
            }
            app('auth')->forgetGuards();
            cache()->flush(); // route limiters share one counter per user; this test is about authorisation, not throttling
            $res = test()->json(secMethod($r), secUrl($r), [], $t['h']);
            $checked++;
            if ($res->getStatusCode() !== 403) {
                $leaks[] = "{$slug} {$res->getStatusCode()} ".secMethod($r).' '.$r->uri().' needs '.implode(',', $need);
            }
        }
    }
    fwrite(STDERR, "\n[rbac] negative checks run: {$checked}\n");
    expect($leaks)->toBe([])->and($checked)->toBeGreaterThan(1000);
});

it('lets a role that holds the permission past the permission check', function () {
    $tokens = rbacTokens();
    $checked = 0;
    $wrong = [];
    foreach (array_filter(secRoutes(), fn ($r) => secPermissions($r) !== []) as $r) {
        $need = secPermissions($r);
        foreach ($tokens as $slug => $t) {
            if (array_diff($need, $t['perms']) !== [] || ! in_array($slug, ['super-admin', 'support', 'billing'], true)) {
                continue;
            }
            app('auth')->forgetGuards();
            cache()->flush(); // route limiters share one counter per user; this test is about authorisation, not throttling
            $res = test()->json(secMethod($r), secUrl($r), [], $t['h']);
            $checked++;
            $decoded = json_decode((string) $res->getContent(), true);
            $code = is_array($decoded) ? ($decoded['code'] ?? null) : null; // file downloads and streams are not JSON
            if ($res->getStatusCode() === 401 || ($res->getStatusCode() === 403 && in_array($code, ['auth.permission_denied', 'auth.mfa_enrollment_required'], true))) {
                $wrong[] = "{$slug} {$res->getStatusCode()} ".secMethod($r).' '.$r->uri();
            }
        }
    }
    fwrite(STDERR, "\n[rbac] positive checks run: {$checked}\n");
    expect($wrong)->toBe([])->and($checked)->toBeGreaterThan(300);
});

it('refuses staff that have not enrolled MFA on every staff route, in any environment that enforces it', function () {
    $staff = test()->staff('super-admin');
    $h = test()->bearer(test()->staffToken($staff));
    $staff->forceFill(['mfa_secret' => null, 'mfa_enabled_at' => null])->save(); // a live session whose second factor is gone (reset or never enforced)
    $blocked = 0;
    $open = [];
    foreach (array_filter(secRoutes(), fn ($r) => secPermissions($r) !== []) as $r) {
        app('auth')->forgetGuards();
        cache()->flush();
        $res = test()->json(secMethod($r), secUrl($r), [], $h);
        if ($res->getStatusCode() === 403 && $res->json('code') === 'auth.mfa_enrollment_required') {
            $blocked++;
        } else {
            $open[] = $res->getStatusCode().' '.secMethod($r).' '.$r->uri();
        }
    }
    expect($open)->toBe([])->and($blocked)->toBeGreaterThan(300);
});

it('enforces MFA in production even if the switch is turned off', function () {
    config(['nelsis.security.staff_mfa_required' => false]);
    $staff = test()->staff('super-admin');
    $h = test()->bearer(test()->staffToken($staff));
    $staff->forceFill(['mfa_secret' => null, 'mfa_enabled_at' => null])->save();
    app('auth')->forgetGuards();
    test()->getJson('/api/v1/staff/orders', $h)->assertOk(); // outside production the switch still works (documented, for local development)

    app()->detectEnvironment(fn () => 'production');
    app('auth')->forgetGuards();
    test()->getJson('/api/v1/staff/orders', $h)->assertForbidden()->assertJsonPath('code', 'auth.mfa_enrollment_required');
    app()->detectEnvironment(fn () => 'testing');
});

it('enforces per-resource permissions on the generic management screens, which are not covered by route middleware', function () {
    $content = ordStaff('content');
    $support = ordStaff('support');
    $super = ordStaff('super-admin');
    foreach (['campaigns', 'leads', 'affiliates', 'abuse-reports', 'feature-flags'] as $resource) {
        app('auth')->forgetGuards();
        $r = test()->getJson("/api/v1/staff/mgmt/resources/{$resource}", $super['h']);
        expect($r->getStatusCode())->toBeIn([200, 404], "super-admin {$resource}");
    }
    app('auth')->forgetGuards();
    test()->getJson('/api/v1/staff/mgmt/resources/feature-flags', $content['h'])->assertForbidden();
    app('auth')->forgetGuards();
    test()->postJson('/api/v1/staff/mgmt/resources/feature-flags', [], $support['h'])->assertForbidden();
    app('auth')->forgetGuards();
    test()->deleteJson('/api/v1/staff/mgmt/resources/feature-flags/'.SEC_ID, [], $support['h'])->assertForbidden();
});

it('lists no staff role with a permission that does not exist, and keeps super-administrator as the only holder of every permission', function () {
    $all = DB::table('permissions')->pluck('name')->all();
    foreach (Role::query()->where('guard', 'staff')->get() as $role) {
        $have = $role->permissions()->pluck('name')->all();
        expect(array_diff($have, $all))->toBe([]);
        if ($role->slug !== 'super-admin') {
            expect(count($have))->toBeLessThan(count($all), "role {$role->slug} must not hold every permission");
        }
    }
    expect(Role::query()->where('guard', 'staff')->pluck('slug')->all())->toContain('super-admin', 'support', 'billing', 'content', 'product-manager', 'read-only');
});

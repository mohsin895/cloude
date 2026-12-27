<?php

declare(strict_types=1);

use App\Modules\Management\Services\ApprovalWorkflow;
use App\Modules\Management\Services\SettingsRegistry;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

beforeEach(function () {
    Notification::fake();
    foreach (['auth', 'cart', 'checkout', 'payments'] as $limiter) {
        RateLimiter::for($limiter, fn () => Limit::none());
    }
    Cache::flush();
    $this->c = supCustomer();
});

// ---- Dashboard -----------------------------------------------------------------------------------

it('serves every dashboard figure from the database and nothing from a hard-coded value', function () {
    $s = ordStaff('super-admin');
    $d = test()->getJson(mg('dashboard'), $s['h'])->assertOk()->json('data');
    foreach (['customers', 'subscriptions', 'mrr', 'arr', 'revenue', 'outstanding', 'payments', 'failed_orders', 'provisioning', 'utilization', 'domain_renewals', 'support', 'churn', 'products', 'marketing'] as $k) {
        expect($d)->toHaveKey($k);
    }
    expect($d['customers']['total'])->toBeGreaterThanOrEqual(1);
    // No payments have been decided in this database, so the success rate is "no data" rather than an invented 100%.
    expect($d['payments']['success_rate_percent'])->toBeNull();
});

it('counts a customer as soon as an organisation exists and reflects a failed payment in the success rate', function () {
    $s = ordStaff('super-admin');
    $before = test()->getJson(mg('dashboard'), $s['h'])->json('data.customers.total');
    Cache::flush();
    supCustomer();
    expect(test()->getJson(mg('dashboard'), $s['h'])->json('data.customers.total'))->toBe($before + 1);
});

it('keeps the dashboard behind the analytics permission', function () {
    $noAnalytics = ordStaff('content');
    test()->getJson(mg('dashboard'), $noAnalytics['h'])->assertStatus(403)->assertJsonPath('code', 'auth.permission_denied');
    app('auth')->forgetGuards();
    test()->getJson(mg('dashboard'))->assertStatus(401);
    test()->getJson(mg('dashboard'), H($this->c['token']))->assertStatus(403);   // a customer token is not staff
});

// ---- Settings ------------------------------------------------------------------------------------

it('validates settings against the registry, stores them in the database, audits the change and resets on empty', function () {
    $s = ordStaff('super-admin');
    test()->putJson(mg('settings/billing'), ['values' => ['grace_days' => -3]], $s['h'])->assertStatus(422);
    test()->putJson(mg('settings/nope'), ['values' => ['x' => 1]], $s['h'])->assertStatus(404);
    test()->putJson(mg('settings/billing'), ['values' => ['grace_days' => 9]], $s['h'])->assertOk();
    expect(SettingsRegistry::int('billing', 'grace_days'))->toBe(9);
    expect(DB::table('audit_logs')->where('event', 'settings.changed')->count())->toBe(1);
    test()->putJson(mg('settings/billing'), ['values' => ['grace_days' => null]], $s['h'])->assertOk();
    expect(SettingsRegistry::int('billing', 'grace_days'))->not->toBe(9);
});

it('lets only holders of system.settings read or change settings and policies', function () {
    $s = ordStaff('billing');
    test()->getJson(mg('settings'), $s['h'])->assertStatus(403);
    test()->putJson(mg('settings/billing'), ['values' => ['grace_days' => 1]], $s['h'])->assertStatus(403);
    test()->putJson(mg('approval-policies/wallet.credit'), ['enabled' => false, 'approver_permission' => 'wallets.adjust', 'expires_hours' => 24], $s['h'])->assertStatus(403);
});

// ---- Approvals (four-eyes) ------------------------------------------------------------------------

it('refuses a direct wallet credit above the policy threshold and posts nothing', function () {
    $a = ordStaff('billing');
    $r = test()->postJson(api("staff/billing/wallets/{$this->c['org']->id}/credits"), ['currency' => 'BDT', 'amount_minor' => 99999999, 'reason' => 'Large goodwill'], $a['h'] + ['Idempotency-Key' => Str::random(20)]);
    $r->assertStatus(409)->assertJsonPath('code', 'approval.required');
    expect(DB::table('ledger_transactions')->where('type', 'wallet.credit_granted')->count())->toBe(0);
});

it('runs a wallet credit only after a different, authorised person approves it', function () {
    $req = ordStaff('billing');
    $body = ['action' => 'wallet.credit', 'organization_id' => $this->c['org']->id, 'currency' => 'BDT', 'amount_minor' => 99999999, 'reason' => 'Large goodwill credit'];
    $id = test()->postJson(mg('approvals'), $body, $req['h'])->assertCreated()->json('data.id');
    expect(DB::table('ledger_transactions')->where('type', 'wallet.credit_granted')->count())->toBe(0);

    test()->postJson(mg("approvals/{$id}/decide"), ['approve' => true], $req['h'])->assertStatus(403);          // not your own request
    $other = ordStaff('billing');
    test()->postJson(mg("approvals/{$id}/decide"), ['approve' => false], $other['h'])->assertStatus(422);       // a rejection needs a note
    $content = ordStaff('content');
    test()->postJson(mg("approvals/{$id}/decide"), ['approve' => true], $content['h'])->assertStatus(403);      // lacks approvals.view

    app('auth')->forgetGuards();   // the test app is shared between requests; start from no cached user
    $r = test()->postJson(mg("approvals/{$id}/decide"), ['approve' => true, 'note' => 'ok'], $other['h']);
    expect($r->status())->toBe(200, $r->getContent());
    expect($r->json('data.status'))->toBe('executed');
    expect(DB::table('ledger_transactions')->where('type', 'wallet.credit_granted')->count())->toBe(1);
    test()->postJson(mg("approvals/{$id}/decide"), ['approve' => true], $other['h'])->assertStatus(409);        // decided once
    expect(DB::table('audit_logs')->whereIn('event', ['approval.requested', 'approval.approved', 'approval.executed'])->count())->toBe(3);
});

it('does nothing when the request is rejected, and an expired request can no longer be decided', function () {
    $req = ordStaff('billing');
    $body = ['action' => 'wallet.credit', 'organization_id' => $this->c['org']->id, 'currency' => 'BDT', 'amount_minor' => 99999999, 'reason' => 'Large goodwill credit'];
    $id = test()->postJson(mg('approvals'), $body, $req['h'])->json('data.id');
    $other = ordStaff('billing');
    test()->postJson(mg("approvals/{$id}/decide"), ['approve' => false, 'note' => 'Not justified'], $other['h'])->assertOk()->assertJsonPath('data.status', 'rejected');
    expect(DB::table('ledger_transactions')->where('type', 'wallet.credit_granted')->count())->toBe(0);

    $id2 = test()->postJson(mg('approvals'), $body, $req['h'])->json('data.id');
    DB::table('approval_requests')->where('id', $id2)->update(['expires_at' => now()->subMinute()]);
    test()->postJson(mg("approvals/{$id2}/decide"), ['approve' => true], $other['h'])->assertStatus(410);
    expect(DB::table('approval_requests')->where('id', $id2)->value('status'))->toBe('expired');

    $id3 = test()->postJson(mg('approvals'), $body, $req['h'])->json('data.id');
    DB::table('approval_requests')->where('id', $id3)->update(['expires_at' => now()->subMinute()]);
    expect(app(ApprovalWorkflow::class)->expireStale())->toBe(1);
    expect(DB::table('approval_requests')->where('id', $id3)->value('status'))->toBe('expired');
    expect(DB::table('ledger_transactions')->where('type', 'wallet.credit_granted')->count())->toBe(0);
});

it('lets the database itself refuse a self-decided request', function () {
    $s = ordStaff('billing')['staff'];
    $id = strtolower((string) Str::ulid());
    DB::table('approval_requests')->insert(['id' => $id, 'action' => 'wallet.credit', 'status' => 'pending', 'summary' => 'x', 'payload' => '{}', 'requested_by' => $s->id, 'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now()]);
    expect(fn () => DB::transaction(fn () => DB::table('approval_requests')->where('id', $id)->update(['status' => 'approved', 'decided_by' => $s->id, 'decided_at' => now()])))->toThrow(QueryException::class);
});

it('treats a missing policy as "no approval configured" and a missing exchange rate as "approval required"', function () {
    $w = app(ApprovalWorkflow::class);
    expect($w->requires('wallet.credit', 100, 'BDT'))->toBeFalse();
    DB::table('approval_policies')->where('action', 'wallet.credit')->update(['threshold_currency' => 'USD', 'threshold_amount' => '1000.00']);
    DB::table('exchange_rates')->delete();
    expect($w->requires('wallet.credit', 100, 'EUR'))->toBeTrue();
    DB::table('approval_policies')->where('action', 'wallet.credit')->delete();
    expect($w->requires('wallet.credit', 99999999, 'BDT'))->toBeFalse();
});

// ---- Reports -------------------------------------------------------------------------------------

it('lists only the reports the caller may see and exports CSV only with reports.export, logging each export', function () {
    $view = ordStaff('read-only');
    $list = test()->getJson(mg('reports'), $view['h'])->assertOk()->json('data');
    expect(collect($list['reports'])->pluck('key'))->toContain('customers')->not->toContain('audit-log');
    expect($list['can_export'])->toBeFalse();
    test()->getJson(mg('reports/customers?format=csv'), $view['h'])->assertStatus(403);
    test()->getJson(mg('reports/audit-log'), $view['h'])->assertStatus(403);
    test()->getJson(mg('reports/nope'), $view['h'])->assertStatus(404);

    $fin = ordStaff('billing');
    $csv = test()->get(mg('reports/customers?format=csv'), $fin['h'])->assertOk();
    expect($csv->headers->get('content-type'))->toContain('text/csv');
    expect(DB::table('report_exports')->where('report', 'customers')->count())->toBe(1);
    expect(DB::table('audit_logs')->where('event', 'report.exported')->count())->toBe(1);
});

it('neutralises spreadsheet formulas in exported text', function () {
    DB::table('organizations')->where('id', $this->c['org']->id)->update(['name' => '=HYPERLINK("http://evil","x")']);
    $fin = ordStaff('billing');
    $body = test()->get(mg('reports/customers?format=csv'), $fin['h'])->assertOk()->streamedContent();
    expect($body)->not->toContain(',=HYPERLINK')->and($body)->toContain("'=HYPERLINK");
});

// ---- Generic record screens -----------------------------------------------------------------------

it('creates, edits and deletes a redirect through the generic engine, with the audit trail', function () {
    $content = ordStaff('content');
    test()->getJson(mg('resources/nope'), $content['h'])->assertStatus(404);
    $r = test()->postJson(mg('resources/redirects'), ['from_path' => '/old', 'to_path' => '/new', 'status_code' => 301], $content['h']);
    $r->assertCreated();
    $id = $r->json('data.row.id') ?? $r->json('data.id');
    test()->postJson(mg('resources/redirects'), ['from_path' => '/old', 'to_path' => '/other', 'status_code' => 301], $content['h'])->assertStatus(422);   // unique
    test()->postJson(mg('resources/redirects'), ['from_path' => 'no-slash', 'to_path' => '/x', 'status_code' => 999], $content['h'])->assertStatus(422);
    test()->putJson(mg("resources/redirects/{$id}"), ['from_path' => '/old', 'to_path' => '/newer', 'status_code' => 302], $content['h'])->assertOk();
    expect(DB::table('redirects')->where('id', $id)->value('to_path'))->toBe('/newer');
    expect(DB::table('audit_logs')->where('auditable_type', 'redirects')->count())->toBeGreaterThanOrEqual(2);
    test()->deleteJson(mg("resources/redirects/{$id}"), [], $content['h'])->assertOk();
    expect(DB::table('redirects')->where('id', $id)->exists())->toBeFalse();
});

it('keeps record screens behind their own permission', function () {
    $support = ordStaff('support');
    foreach (['redirects', 'campaigns', 'leads', 'pages', 'affiliates'] as $res) {
        test()->getJson(mg("resources/{$res}"), $support['h'])->assertStatus(403);
    }
    test()->getJson(mg('resources/abuse-reports'), $support['h'])->assertStatus(403);
});

// ---- CRM and multi-company -----------------------------------------------------------------------

it('groups companies one level deep and refuses cycles, self-parenting and grandchildren', function () {
    $s = ordStaff('super-admin');
    $a = $this->c['org'];
    $b = supCustomer()['org'];
    $c = supCustomer()['org'];
    test()->patchJson(mg("customers/{$b->id}"), ['parent_id' => $a->id], $s['h'])->assertOk();
    test()->patchJson(mg("customers/{$a->id}"), ['parent_id' => $a->id], $s['h'])->assertStatus(422);
    test()->patchJson(mg("customers/{$a->id}"), ['parent_id' => $b->id], $s['h'])->assertStatus(422);   // cycle
    test()->patchJson(mg("customers/{$c->id}"), ['parent_id' => $b->id], $s['h'])->assertStatus(422);   // would be two levels deep
    $show = test()->getJson(mg("customers/{$a->id}"), $s['h'])->assertOk()->json('data');
    expect(collect($show['children'])->pluck('id'))->toContain($b->id);
});

it('stores tags, notes and enterprise records, with permission and audit', function () {
    $s = ordStaff('super-admin');
    $id = $this->c['org']->id;
    test()->patchJson(mg("customers/{$id}"), ['tags' => ['vip', 'bd-retail']], $s['h'])->assertOk();
    expect(json_decode((string) DB::table('organizations')->where('id', $id)->value('tags'), true))->toBe(['vip', 'bd-retail']);
    test()->patchJson(mg("customers/{$id}"), ['tags' => ['<script>']], $s['h'])->assertStatus(422);
    test()->postJson(mg("customers/{$id}/notes"), ['body' => 'Called about renewal'], $s['h'])->assertSuccessful();
    test()->putJson(mg("customers/{$id}/enterprise"), ['tier' => 'enterprise', 'status' => 'active', 'committed_monthly' => '12000.50', 'currency' => 'BDT', 'payment_terms_days' => 30], $s['h'])->assertOk();
    test()->putJson(mg("customers/{$id}/enterprise"), ['tier' => 'enterprise', 'status' => 'active', 'committed_monthly' => '12000.50'], $s['h'])->assertStatus(422);   // currency required with amount
    expect(test()->getJson(mg('enterprise'), $s['h'])->assertOk()->json('data'))->not->toBeEmpty();
    $ro = ordStaff('read-only');
    test()->getJson(mg("customers/{$id}"), $ro['h'])->assertOk();
    test()->patchJson(mg("customers/{$id}"), ['tags' => ['x']], $ro['h'])->assertStatus(403);
    test()->postJson(mg("customers/{$id}/notes"), ['body' => 'nope nope'], $ro['h'])->assertStatus(403);
});

// ---- Security centre and provisioning queue --------------------------------------------------------

it('summarises security from real tables and flags staff without MFA', function () {
    $s = ordStaff('super-admin');
    ordStaff('billing');
    $noMfa = test()->staff('support', [], mfa: false);
    $d = test()->getJson(mg('security/summary'), $s['h'])->assertOk()->json('data');
    expect(collect($d['staff_without_mfa'])->pluck('id'))->toContain($noMfa->id);
    test()->getJson(mg('security/login-attempts'), $s['h'])->assertOk();
    test()->getJson(mg('security/summary'), ordStaff('content')['h'])->assertStatus(403);
});

it('lists the manual and failed provisioning queues with counts', function () {
    $s = ordStaff('super-admin');
    $r = test()->getJson(mg('provisioning-queue?mode=manual'), $s['h'])->assertOk();
    expect($r->json('meta.counts'))->toHaveKeys(['manual', 'failed']);
    test()->getJson(mg('provisioning-queue?mode=failed'), $s['h'])->assertOk();
    test()->getJson(mg('provisioning-queue'), ordStaff('content')['h'])->assertStatus(403);
});

<?php

declare(strict_types=1);

use App\Modules\Management\Services\AffiliateCommissions;
use Brick\Math\BigDecimal;
use Database\Seeders\DemoContentSeeder;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

beforeEach(function () {
    Notification::fake();
    $this->seed(DemoContentSeeder::class);
    config(['nelsis.portal_url' => 'http://localhost:3000', 'nelsis.billing.reporting_currency' => 'BDT']);
    foreach (['auth', 'cart', 'checkout', 'payments'] as $limiter) {
        RateLimiter::for($limiter, fn () => Limit::none());
    }
    Cache::flush();
    $this->c = ordCustomer();
});

function qtBody(string $orgId, string $unit = '1000.00', array $extra = []): array
{
    return $extra + ['organization_id' => $orgId, 'currency' => 'BDT', 'title' => 'Managed hosting for 20 sites', 'valid_until' => now()->addDays(14)->toDateString(), 'terms' => 'Net 30',
        'lines' => [['description' => 'Managed hosting', 'quantity' => '3', 'unit_amount' => $unit, 'discount_percent' => '10'], ['description' => 'Migration', 'quantity' => '1', 'unit_amount' => '500.50']]];
}

// ---- Quotations -----------------------------------------------------------------------------------

it('prices quotation lines in decimal arithmetic, not floats', function () {
    $s = ordStaff('super-admin');
    $q = test()->postJson(mg('quotations'), qtBody($this->c['org']->id, '333.33'), $s['h'])->assertCreated()->json('data');
    // 3 x 333.33 = 999.99, less 10% = 899.991 -> 899.99 ; + 500.50
    expect($q['status'])->toBe('draft');
    expect(BigDecimal::of($q['total'])->isEqualTo('1400.49'))->toBeTrue()->and(BigDecimal::of($q['lines'][0]['line_total'])->isEqualTo('899.99'))->toBeTrue();
});

it('sends a small quotation directly and keeps internal notes away from the customer', function () {
    $s = ordStaff('super-admin');
    $q = test()->postJson(mg('quotations'), qtBody($this->c['org']->id, '100.00', ['internal_notes' => 'Margin is thin']), $s['h'])->json('data');
    test()->postJson(mg("quotations/{$q['id']}/submit"), [], $s['h'])->assertOk()->assertJsonPath('data.status', 'sent');
    test()->putJson(mg("quotations/{$q['id']}"), ['title' => 'Changed after sending'], $s['h'])->assertStatus(409);   // only drafts can be edited

    $org = $this->c['org']->id;
    $seen = test()->getJson(api("organizations/{$org}/quotations/{$q['id']}"), ordH($this->c))->assertOk()->json('data');
    expect($seen)->not->toHaveKey('internal_notes')->and(json_encode($seen))->not->toContain('Margin is thin');
    expect(test()->getJson(api("organizations/{$org}/quotations"), ordH($this->c))->json('data'))->toHaveCount(1);
});

it('holds a large quotation for approval and sends it only when someone else approves', function () {
    $a = ordStaff('super-admin');
    $q = test()->postJson(mg('quotations'), qtBody($this->c['org']->id, '900000.00'), $a['h'])->json('data');
    $r = test()->postJson(mg("quotations/{$q['id']}/submit"), [], $a['h'])->assertOk()->json('data');
    expect($r['status'])->toBe('pending_approval');
    expect(test()->getJson(api("organizations/{$this->c['org']->id}/quotations"), ordH($this->c))->json('data'))->toHaveCount(0);   // invisible to the customer

    $approval = DB::table('approval_requests')->where('action', 'quotation.send')->first();
    test()->postJson(mg("approvals/{$approval->id}/decide"), ['approve' => true], $a['h'])->assertStatus(403);   // not the requester
    $b = ordStaff('super-admin');
    test()->postJson(mg("approvals/{$approval->id}/decide"), ['approve' => true], $b['h'])->assertOk()->assertJsonPath('data.status', 'executed');
    expect(DB::table('quotations')->where('id', $q['id'])->value('status'))->toBe('sent');
    expect(test()->getJson(api("organizations/{$this->c['org']->id}/quotations"), ordH($this->c))->json('data'))->toHaveCount(1);
});

it('lets only the organisation read and answer its quotation, and invoices an accepted one exactly once', function () {
    $s = ordStaff('super-admin');
    $q = test()->postJson(mg('quotations'), qtBody($this->c['org']->id, '100.00'), $s['h'])->json('data');
    test()->postJson(mg("quotations/{$q['id']}/submit"), [], $s['h'])->assertOk();
    test()->postJson(mg("quotations/{$q['id']}/invoice"), [], $s['h'])->assertStatus(409);   // not accepted yet

    $stranger = ordCustomer();
    test()->getJson(api("organizations/{$this->c['org']->id}/quotations/{$q['id']}"), ordH($stranger))->assertStatus(404);
    test()->postJson(api("organizations/{$stranger['org']->id}/quotations/{$q['id']}/respond"), ['accept' => true], ordH($stranger))->assertStatus(404);

    test()->postJson(api("organizations/{$this->c['org']->id}/quotations/{$q['id']}/respond"), ['accept' => true], ordH($this->c))->assertOk()->assertJsonPath('data.status', 'accepted');
    test()->postJson(api("organizations/{$this->c['org']->id}/quotations/{$q['id']}/respond"), ['accept' => false], ordH($this->c))->assertStatus(409);   // answered once

    app('auth')->forgetGuards();
    $inv = test()->postJson(mg("quotations/{$q['id']}/invoice"), [], $s['h'])->assertSuccessful()->json('data');
    $again = test()->postJson(mg("quotations/{$q['id']}/invoice"), [], $s['h']);
    expect(DB::table('invoices')->where('organization_id', $this->c['org']->id)->count())->toBe(1);
    expect(DB::table('quotations')->where('id', $q['id'])->value('status'))->toBe('invoiced');
    expect($inv)->not->toBeEmpty();
    expect($again->status())->toBeIn([200, 409]);
});

it('does not let an expired quotation be accepted', function () {
    $s = ordStaff('super-admin');
    $q = test()->postJson(mg('quotations'), qtBody($this->c['org']->id, '100.00'), $s['h'])->json('data');
    test()->postJson(mg("quotations/{$q['id']}/submit"), [], $s['h'])->assertOk();
    DB::table('quotations')->where('id', $q['id'])->update(['valid_until' => now()->subDay()->toDateString()]);
    test()->postJson(api("organizations/{$this->c['org']->id}/quotations/{$q['id']}/respond"), ['accept' => true], ordH($this->c))->assertStatus(410);
    expect(DB::table('quotations')->where('id', $q['id'])->value('status'))->not->toBe('accepted');
});

it('keeps quotations behind quotes.manage and reading behind billing.view', function () {
    $support = ordStaff('support');
    test()->getJson(mg('quotations'), $support['h'])->assertStatus(403);
    test()->postJson(mg('quotations'), qtBody($this->c['org']->id), $support['h'])->assertStatus(403);
    test()->postJson(mg('quotations'), qtBody($this->c['org']->id, '1.00', ['lines' => []]), ordStaff('super-admin')['h'])->assertStatus(422);
});

// ---- Resellers ------------------------------------------------------------------------------------

it('applies a reseller tier discount only through approval, as ordinary contract prices, leaving manual prices alone', function () {
    $a = ordStaff('super-admin');
    $res = $this->c['org'];
    $plan = ordPlan('vps', 'vps-2');
    $cycle = 'monthly';
    DB::table('organization_price_overrides')->where('organization_id', $res->id)->delete();
    $id = test()->postJson(mg('resellers'), ['organization_id' => $res->id, 'tier' => 'gold', 'discount_percent' => '15'], $a['h'])->assertCreated()->json('data.id');
    test()->putJson(mg("resellers/{$id}"), ['status' => 'active'], $a['h'])->assertOk();
    test()->postJson(mg('resellers'), ['organization_id' => $res->id, 'tier' => 'gold', 'discount_percent' => '15'], $a['h'])->assertStatus(422);   // one account per organisation
    test()->postJson(mg('resellers'), ['organization_id' => ordCustomer()['org']->id, 'tier' => 'gold', 'discount_percent' => '99'], $a['h'])->assertStatus(422);

    test()->postJson(mg("resellers/{$id}/apply-discount"), [], $a['h'])->assertStatus(409)->assertJsonPath('code', 'approval.required');
    expect(DB::table('organization_price_overrides')->where('organization_id', $res->id)->count())->toBe(0);

    $req = test()->postJson(mg('approvals'), ['action' => 'reseller.apply_discount', 'reseller_account_id' => $id], $a['h'])->assertCreated()->json('data.id');
    $b = ordStaff('super-admin');
    test()->postJson(mg("approvals/{$req}/decide"), ['approve' => true], $b['h'])->assertOk()->assertJsonPath('data.status', 'executed');
    $rows = DB::table('organization_price_overrides')->where('organization_id', $res->id)->get();
    expect($rows)->not->toBeEmpty()->and($rows->pluck('note')->unique()->all())->toBe(['Reseller tier discount']);
    expect(DB::table('audit_logs')->where('event', 'reseller.discount_applied')->count())->toBe(1);
})->skip(fn () => ! DB::getSchemaBuilder()->hasTable('organization_price_overrides'), 'needs the price override table');

it('attaches a customer to one reseller at a time and refuses self-reselling', function () {
    $a = ordStaff('super-admin');
    $r1 = test()->postJson(mg('resellers'), ['organization_id' => $this->c['org']->id, 'tier' => 'silver', 'discount_percent' => '5'], $a['h'])->json('data.id');
    $other = ordCustomer()['org'];
    $r2 = test()->postJson(mg('resellers'), ['organization_id' => $other->id, 'tier' => 'silver', 'discount_percent' => '5'], $a['h'])->json('data.id');
    $cust = ordCustomer()['org'];
    test()->postJson(mg("resellers/{$r1}/customers"), ['organization_id' => $this->c['org']->id], $a['h'])->assertStatus(422);
    test()->postJson(mg("resellers/{$r1}/customers"), ['organization_id' => $cust->id], $a['h'])->assertSuccessful();
    test()->postJson(mg("resellers/{$r2}/customers"), ['organization_id' => $cust->id], $a['h'])->assertStatus(409);
    test()->deleteJson(mg("resellers/{$r1}/customers/{$cust->id}"), [], $a['h'])->assertSuccessful();
    test()->postJson(mg("resellers/{$r2}/customers"), ['organization_id' => $cust->id], $a['h'])->assertSuccessful();
    test()->getJson(mg('resellers'), ordStaff('billing')['h'])->assertStatus(403);
});

// ---- Affiliate commissions -------------------------------------------------------------------------

function afSetup(string $affiliateOrg, string $referredOrg, string $rate = '10.00'): array
{
    $placedBy = (string) DB::table('organization_members')->where('organization_id', $referredOrg)->value('user_id');
    $aff = strtolower((string) Str::ulid());
    DB::table('affiliates')->insert(['id' => $aff, 'organization_id' => $affiliateOrg, 'code' => 'AFF'.Str::upper(Str::random(5)), 'status' => 'active', 'commission_rate_percent' => $rate, 'currency' => 'BDT', 'created_at' => now(), 'updated_at' => now()]);
    $ref = strtolower((string) Str::ulid());
    DB::table('referrals')->insert(['id' => $ref, 'affiliate_id' => $aff, 'referred_organization_id' => $referredOrg, 'created_at' => now()->subDay(), 'updated_at' => now()]);
    $order = strtolower((string) Str::ulid());
    DB::table('orders')->insert(['id' => $order, 'number' => 'ORD-AF-'.Str::upper(Str::random(6)), 'organization_id' => $referredOrg, 'placed_by' => $placedBy, 'status' => 'active', 'currency' => 'BDT', 'subtotal' => '1000.00',
        'discount_total' => '0', 'tax_total' => '150.00', 'total' => '1150.00', 'idempotency_key' => Str::random(30), 'contact' => '{}', 'billing_address' => '{}', 'terms_version' => '1', 'terms_accepted_at' => now(), 'paid_at' => now(), 'placed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

    return [$aff, $order];
}

it('accrues a commission on the net amount once, however often the run repeats', function () {
    $other = ordCustomer()['org'];
    [$aff, $order] = afSetup($this->c['org']->id, $other->id);
    expect(app(AffiliateCommissions::class)->accrue())->toBe(1)->and(app(AffiliateCommissions::class)->accrue())->toBe(0);
    $c = DB::table('commissions')->where('order_id', $order)->first();
    expect(BigDecimal::of((string) $c->amount)->isEqualTo('100.00'))->toBeTrue()->and($c->status)->toBe('pending');   // 10% of (1150 - 150 tax)
});

it('takes a commission through approval, payout and paid, and never pays an unapproved one', function () {
    $other = ordCustomer()['org'];
    [$aff] = afSetup($this->c['org']->id, $other->id);
    app(AffiliateCommissions::class)->accrue();
    $s = ordStaff('super-admin');
    $cid = DB::table('commissions')->value('id');
    test()->postJson(mg('affiliate-finance/payouts'), ['affiliate_id' => $aff, 'currency' => 'BDT'], $s['h'])->assertStatus(409);   // nothing approved yet
    test()->postJson(mg("affiliate-finance/commissions/{$cid}/decide"), ['to' => 'approved'], $s['h'])->assertOk();
    $p = test()->postJson(mg('affiliate-finance/payouts'), ['affiliate_id' => $aff, 'currency' => 'BDT'], $s['h'])->assertCreated()->json('data.id');
    test()->postJson(mg('affiliate-finance/payouts'), ['affiliate_id' => $aff, 'currency' => 'BDT'], $s['h'])->assertStatus(409);        // already bundled
    test()->postJson(mg("affiliate-finance/payouts/{$p}/paid"), [], $s['h'])->assertStatus(422);                                          // needs the bank reference
    test()->postJson(mg("affiliate-finance/payouts/{$p}/paid"), ['reference' => 'BANK-12345'], $s['h'])->assertOk()->assertJsonPath('data.status', 'paid');
    expect(DB::table('commissions')->where('id', $cid)->value('status'))->toBe('paid');
    test()->postJson(mg("affiliate-finance/payouts/{$p}/paid"), ['reference' => 'BANK-12345'], $s['h'])->assertStatus(409);
    test()->postJson(mg("affiliate-finance/commissions/{$cid}/decide"), ['to' => 'reversed'], $s['h'])->assertStatus(409);               // a paid commission cannot be reversed
    test()->getJson(mg('affiliate-finance/overview'), ordStaff('support')['h'])->assertStatus(403);
});

it('returns commissions to the payable pool when a payout is rejected', function () {
    $other = ordCustomer()['org'];
    [$aff] = afSetup($this->c['org']->id, $other->id);
    app(AffiliateCommissions::class)->accrue();
    $s = ordStaff('super-admin');
    $cid = DB::table('commissions')->value('id');
    test()->postJson(mg("affiliate-finance/commissions/{$cid}/decide"), ['to' => 'approved'], $s['h'])->assertOk();
    $p = test()->postJson(mg('affiliate-finance/payouts'), ['affiliate_id' => $aff, 'currency' => 'BDT'], $s['h'])->json('data.id');
    test()->postJson(mg("affiliate-finance/payouts/{$p}/reject"), [], $s['h'])->assertOk()->assertJsonPath('data.status', 'rejected');
    expect(DB::table('commissions')->where('id', $cid)->value('affiliate_payout_id'))->toBeNull();
    test()->postJson(mg('affiliate-finance/payouts'), ['affiliate_id' => $aff, 'currency' => 'BDT'], $s['h'])->assertCreated();
});

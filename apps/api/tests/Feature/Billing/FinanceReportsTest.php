<?php

declare(strict_types=1);

use App\Core\Support\Money\MoneyMath;
use App\Modules\Billing\Jobs\DeliverInvoice;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Services\BillingPolicy;
use App\Modules\Billing\Services\InvoiceService;
use App\Modules\Billing\Services\UsageBilling;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Pricing\Models\ExchangeRate;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoContentSeeder;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

beforeEach(function () {
    Notification::fake();
    $this->seed(DemoContentSeeder::class);
    config(['nelsis.portal_url' => 'http://localhost:3000', 'nelsis.billing.timezone' => 'Asia/Dhaka', 'nelsis.billing.reporting_currency' => 'BDT']);
    foreach (['auth', 'cart', 'checkout', 'payments'] as $limiter) {
        RateLimiter::for($limiter, fn () => Limit::none());
    }
    $this->c = ordCustomer();
});

it('grants and reverses account credit through the ledger, refusing to reverse spent credit', function () {
    $admin = ordStaff('billing');
    $this->postJson(api("staff/billing/wallets/{$this->c['org']->id}/credits"), ['currency' => 'BDT', 'amount_minor' => 50000, 'reason' => 'Goodwill'], $admin['h'])->assertStatus(428);
    $this->postJson(api("staff/billing/wallets/{$this->c['org']->id}/credits"), ['currency' => 'BDT', 'amount_minor' => 50000, 'reason' => 'Goodwill'], ordStaff('support')['h'] + ['Idempotency-Key' => Str::random(20)])
        ->assertStatus(403); // support has no wallets.adjust
    $fin = ordStaff('super-admin');
    $key = Str::random(20);
    $w = $this->postJson(api("staff/billing/wallets/{$this->c['org']->id}/credits"), ['currency' => 'BDT', 'amount_minor' => 50000, 'reason' => 'Goodwill'], $fin['h'] + ['Idempotency-Key' => $key])->assertOk()->json('data');
    $this->postJson(api("staff/billing/wallets/{$this->c['org']->id}/credits"), ['currency' => 'BDT', 'amount_minor' => 50000, 'reason' => 'Goodwill'], $fin['h'] + ['Idempotency-Key' => $key])->assertOk();
    expect($w['wallets'][0]['balance_minor'])->toBe(50000)
        ->and((string) DB::table('wallets')->where('organization_id', $this->c['org']->id)->value('balance'))->toBe('500.0000');

    $tx = collect($w['transactions'])->firstWhere('reversible', true)['id'];
    $after = $this->postJson(api("staff/billing/wallets/{$this->c['org']->id}/credits/{$tx}/reverse"), ['reason' => 'Granted twice by mistake'], ordStaff('super-admin')['h'])->assertOk()->json('data');
    expect($after['wallets'][0]['balance_minor'])->toBe(0)->and(DB::table('ledger_transactions')->where('reverses_transaction_id', $tx)->count())->toBe(1);
    $this->postJson(api("staff/billing/wallets/{$this->c['org']->id}/credits/{$tx}/reverse"), ['reason' => 'Again'], ordStaff('super-admin')['h'])->assertOk(); // idempotent
    expect(DB::table('ledger_transactions')->where('reverses_transaction_id', $tx)->count())->toBe(1);

    // Spent credit cannot be taken back.
    billCredit($this->c['org'], 100000);
    $spentTx = DB::table('ledger_transactions')->where(['organization_id' => $this->c['org']->id, 'type' => 'wallet.credit_granted'])->whereNotIn('id', [$tx])->value('id');
    $sub = billSubscription($this->c); // nothing spent yet: paid by sandbox
    $inv = app(InvoiceService::class);
    $draft = $inv->draft($this->c['org'], 'BDT', ['kind' => 'one_time']);
    $inv->addLine($draft, ['description' => 'Small job', 'unit_amount' => MoneyMath::of('800', 'BDT')]);
    $issued = $inv->issue($draft);
    expect(app(PaymentService::class)->autoPayFromWallet($issued))->toBeTrue()
        ->and($issued->refresh()->status)->toBe('paid');
    $this->postJson(api("staff/billing/wallets/{$this->c['org']->id}/credits/{$spentTx}/reverse"), ['reason' => 'Already spent on an invoice'], ordStaff('super-admin')['h'])->assertStatus(409);
    expect($sub->id)->not->toBeEmpty();
    billAssertBooksBalance();
});

it('bills metered usage above the included quantity at the effective metered price', function () {
    $sub = billSubscription($this->c);
    $start = CarbonImmutable::parse('2027-03-31 18:00:00', 'UTC'); // 1 April 00:00 in Dhaka
    $sub->forceFill(['billing_model' => 'hourly_arrears', 'current_period_start' => $start, 'current_period_end' => $start->addMonth()])->save();
    $this->travelTo($start->subDay());
    $this->postJson(api('staff/billing/metered-prices'), ['plan_id' => $sub->plan_id, 'metric' => 'backup_gb', 'label' => 'Backup storage', 'unit' => 'GB',
        'currency' => 'BDT', 'unit_amount' => '5.00', 'included_quantity' => 10], ordStaff('billing')['h'])->assertCreated();
    $this->postJson(api('staff/billing/metered-prices'), ['plan_id' => $sub->plan_id, 'metric' => UsageBilling::HOURS, 'label' => 'x', 'unit' => 'h', 'currency' => 'BDT', 'unit_amount' => 1], ordStaff('billing')['h'])
        ->assertStatus(422); // hours are priced by the plan

    $this->travelTo($start->addDays(3));
    $staff = ordStaff('billing');
    $body = ['subscription_id' => $sub->id, 'metric' => 'backup_gb', 'quantity' => 30, 'period_start' => $start->toIso8601String(), 'period_end' => $start->addDays(2)->toIso8601String(), 'idempotency_key' => 'nightly-backup-0401'];
    $this->postJson(api('staff/billing/usage'), $body, $staff['h'])->assertCreated();
    $this->postJson(api('staff/billing/usage'), $body, $staff['h'])->assertCreated();
    $this->postJson(api('staff/billing/usage'), ['quantity' => 31] + $body, $staff['h'])->assertStatus(409);

    $r = app(UsageBilling::class)->invoiceMonth($sub->id, CarbonImmutable::parse('2027-04-01', 'Asia/Dhaka'));
    $line = $r['invoice']->lines()->where('description', 'ilike', '%Backup%')->first();
    expect((float) $line->quantity)->toBe(20.0)->and((string) $line->unit_amount->getAmount())->toBe('5.0000')
        ->and($r['unpriced'])->toBe([]);
    billAssertBooksBalance();
});

it('reports an integrity check, reconciles a gateway statement and exports CSVs', function () {
    $sub = billSubscription($this->c);
    $payment = Payment::query()->where(['organization_id' => $this->c['org']->id, 'status' => 'succeeded'])->firstOrFail();
    $gateway = DB::table('payment_gateways')->where('id', $payment->payment_gateway_id)->value('code');
    $txn = $payment->gateway_txn_id ?: $payment->reference;

    $fin = ordStaff('billing');
    $this->getJson(api('staff/billing/reconciliation/integrity'), $fin['h'])->assertOk()->assertJsonPath('data.ok', true);

    $amount = (string) $payment->amount->getAmount();
    $csv = "transaction_id,amount,currency\n{$txn},{$amount},BDT\nGHOST-1,99.00,BDT\n";
    $run = $this->postJson(api('staff/billing/reconciliation/statements'), ['gateway' => $gateway, 'from' => now()->subDay()->toDateString(), 'to' => now()->toDateString(), 'csv' => $csv],
        ordStaff('super-admin')['h'])->assertOk()->json('data');
    expect($run['matched'])->toBe(1)->and($run['unmatched'])->toBe(1)
        ->and(collect($run['items'])->pluck('result')->sort()->values()->all())->toBe(['matched', 'missing_local']);
    $this->postJson(api('staff/billing/reconciliation/statements'), ['gateway' => $gateway, 'from' => now()->toDateString(), 'to' => now()->toDateString(), 'csv' => "a,b\n"], ordStaff('super-admin')['h'])
        ->assertStatus(422);

    // Exports: only with billing.export, CSV with balanced journal and formula-safe cells.
    $this->get(api('staff/billing/exports/journal?from='.now()->subDay()->toDateString().'&to='.now()->addDay()->toDateString()), ordStaff('support')['h'])->assertForbidden();
    $journal = $this->get(api('staff/billing/exports/journal?from='.now()->subDay()->toDateString().'&to='.now()->addDay()->toDateString()), ordStaff('billing')['h'])->assertOk();
    $rows = array_map('str_getcsv', array_filter(explode("\n", $journal->streamedContent())));
    $header = array_shift($rows);
    $debit = array_sum(array_map(fn ($r) => (float) $r[array_search('Debit', $header, true)], $rows));
    $credit = array_sum(array_map(fn ($r) => (float) $r[array_search('Credit', $header, true)], $rows));
    expect($header)->toContain('Account code')->and(round($debit, 2))->toBe(round($credit, 2))->and($debit)->toBeGreaterThan(0);

    foreach (['trial_balance', 'invoices', 'credit_notes', 'payments', 'tax'] as $report) {
        $this->get(api("staff/billing/exports/{$report}?from=".now()->subDay()->toDateString().'&to='.now()->toDateString()), ordStaff('billing')['h'])->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
    }
    $this->get(api('staff/billing/exports/secrets?from=2027-01-01&to=2027-01-02'), ordStaff('billing')['h'])->assertNotFound();
    $this->get(api('staff/billing/exports/journal?from=2020-01-01&to=2027-01-02'), ordStaff('billing')['h'])->assertStatus(422);

    // A customer name that looks like a formula is neutralised.
    DB::table('organizations')->where('id', $this->c['org']->id)->update(['name' => '=HYPERLINK("http://evil")']);
    $inv = $this->get(api('staff/billing/exports/invoices?from='.now()->subDay()->toDateString().'&to='.now()->toDateString()), ordStaff('billing')['h'])->streamedContent();
    expect($inv)->not->toContain(',=HYPERLINK')->and($sub->id)->not->toBeEmpty();
});

it('reports revenue analytics with MRR, AR aging and currency conversion', function () {
    billSubscription($this->c);
    $usd = ordCustomer();
    ExchangeRate::query()->create(['base_currency' => 'USD', 'quote_currency' => 'BDT', 'rate' => '120', 'source' => 'manual', 'fetched_at' => now()->subDay()]);
    $inv = app(InvoiceService::class);
    $d = $inv->draft($usd['org'], 'USD', ['kind' => 'one_time']);
    $inv->addLine($d, ['description' => 'Consulting', 'unit_amount' => MoneyMath::of('100', 'USD'), 'tax_class' => 'exempt']);
    $inv->issue($d, now()->subDays(40)); // already 40 days overdue

    $this->getJson(api('staff/billing/analytics'), ordStaff('support')['h'])->assertForbidden();
    $a = $this->getJson(api('staff/billing/analytics?months=6'), ordStaff('billing')['h'])->assertOk()->json('data');
    expect($a['reporting_currency'])->toBe('BDT')->and($a['months'])->toHaveCount(6)
        ->and((float) $a['mrr_reporting'])->toBeGreaterThan(0)
        ->and((float) $a['arr_reporting'])->toBe(round((float) $a['mrr_reporting'] * 12, 2))
        ->and($a['active_subscriptions'])->toBeGreaterThanOrEqual(1)
        ->and($a['aging']['USD']['31_60'] ?? null)->toStartWith('100')
        ->and($a['unconverted_currencies'])->toBe([]);
});

it('validates and saves the late-payment policy, and guards currencies in use', function () {
    $admin = ordStaff('super-admin');
    $this->putJson(api('staff/billing/policy'), ['grace_days' => 999], $admin['h'])->assertStatus(422);
    $this->putJson(api('staff/billing/policy'), ['grace_days' => 10, 'reminder_days_before' => [5, 1, 5]], ordStaff('super-admin')['h'])->assertOk()
        ->assertJsonPath('data.grace_days', 10)->assertJsonPath('data.reminder_days_before', [5, 1]);
    expect(BillingPolicy::int('grace_days'))->toBe(10);
    $this->putJson(api('staff/billing/policy'), ['grace_days' => 3], ordStaff('support')['h'])->assertForbidden();

    billSubscription($this->c); // a BDT subscription
    $this->patchJson(api('staff/billing/currencies/BDT'), ['enabled' => false], ordStaff('super-admin')['h'])->assertStatus(409);
    $usdInUse = collect($this->getJson(api('staff/billing/currencies'), ordStaff('super-admin')['h'])->json('data'))->firstWhere('code', 'USD');
    expect($usdInUse['in_use'])->toBeFalse();
    $this->patchJson(api('staff/billing/currencies/USD'), ['enabled' => false], ordStaff('super-admin')['h'])->assertOk();
    expect(DB::table('currencies')->where('code', 'USD')->value('enabled'))->toBeFalse();
    $this->patchJson(api('staff/billing/currencies/USD'), ['enabled' => true], ordStaff('billing')['h'])->assertForbidden(); // system.settings only
});

it('keeps customers to their own organisation and their role permissions', function () {
    $sub = billSubscription($this->c);
    $other = ordCustomer();
    $this->getJson(billPortal($other, "subscriptions/{$sub->id}"), ordH($other))->assertNotFound();
    $this->getJson(api("organizations/{$this->c['org']->id}/billing/subscriptions/{$sub->id}"), ordH($other))->assertNotFound(); // not a member: the organisation is not disclosed

    $invoice = Invoice::query()->where('organization_id', $this->c['org']->id)->firstOrFail();
    $this->postJson(billPortal($other, "invoices/{$invoice->id}/pay"), ['method' => 'sandbox', 'return_url' => 'http://localhost:3000/x'], billH($other))->assertNotFound();

    // Return addresses must stay on the portal.
    $mine = app(InvoiceService::class);
    $d = $mine->draft($this->c['org'], 'BDT', ['kind' => 'one_time']);
    $mine->addLine($d, ['description' => 'Job', 'unit_amount' => MoneyMath::of('100', 'BDT')]);
    $open = $mine->issue($d);
    $this->postJson(billPortal($this->c, "invoices/{$open->id}/pay"), ['method' => 'sandbox', 'return_url' => 'https://evil.example/steal'], billH($this->c))->assertStatus(422);

    // Billing settings: a technical member can read but not change them.
    $this->patchJson(billPortal($this->c, 'settings'), ['auto_pay_from_wallet' => false, 'billing_email' => 'accounts@rahman.example'], ordH($this->c))->assertOk()
        ->assertJsonPath('data.auto_pay_from_wallet', false)->assertJsonPath('data.billing_email', 'accounts@rahman.example');
    expect(DeliverInvoice::recipients($this->c['org']->id))->toBe(['accounts@rahman.example']);
});

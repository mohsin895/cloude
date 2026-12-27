<?php

declare(strict_types=1);

use App\Core\Support\Money\MoneyMath;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Notifications\InvoiceIssued;
use App\Modules\Billing\Services\BillingRunner;
use App\Modules\Billing\Services\Dunning;
use App\Modules\Billing\Services\RecurringInvoices;
use App\Modules\Billing\Services\UsageBilling;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\SubscriptionEngine;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoContentSeeder;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

beforeEach(function () {
    Notification::fake();
    $this->seed(DemoContentSeeder::class);
    config(['nelsis.portal_url' => 'http://localhost:3000', 'nelsis.billing.timezone' => 'Asia/Dhaka']);
    foreach (['auth', 'cart', 'checkout', 'payments'] as $limiter) {
        RateLimiter::for($limiter, fn () => Limit::none());
    }
    $this->c = ordCustomer();
});

it('keeps the anchor day through short months without drift', function () {
    $jan31 = CarbonImmutable::parse('2027-01-31 00:00:00', 'UTC');
    $feb = SubscriptionEngine::periodEnd($jan31, 'monthly', 31);
    $mar = SubscriptionEngine::periodEnd($feb, 'monthly', 31);
    expect($feb->toDateString())->toBe('2027-02-28')->and($mar->toDateString())->toBe('2027-03-31')
        ->and(SubscriptionEngine::periodEnd(CarbonImmutable::parse('2028-01-31', 'UTC'), 'monthly', 31)->toDateString())->toBe('2028-02-29')
        ->and(SubscriptionEngine::periodEnd($jan31, 'annual', 31)->toDateString())->toBe('2028-01-31');

    // Recurring templates run at local midnight on the anchor day (Dhaka is UTC+6, no DST).
    $run = RecurringInvoices::firstRun(CarbonImmutable::parse('2027-03-10 12:00', 'UTC'), 15, 'Asia/Dhaka');
    expect($run->utc()->format('Y-m-d H:i'))->toBe('2027-03-14 18:00')
        ->and(RecurringInvoices::nextRun($run, 'monthly', 15, 'Asia/Dhaka')->utc()->format('Y-m-d H:i'))->toBe('2027-04-14 18:00');
});

it('raises exactly one renewal invoice however often the billing run repeats, and auto-pays from credit', function () {
    $sub = billSubscription($this->c);
    $end = $sub->current_period_end;
    $this->travelTo($end->subDays(6));

    $runner = app(BillingRunner::class);
    $runner->run();
    $runner->run(); // same hour: skipped
    $this->travel(2)->hours();
    $runner->run(); // next hour: runs again, finds the renewal already raised
    app(SubscriptionEngine::class)->renew($sub->id, CarbonImmutable::now());

    $renewals = Invoice::query()->where(['subscription_id' => $sub->id, 'kind' => 'renewal'])->get();
    expect($renewals)->toHaveCount(1)
        ->and($renewals[0]->period_start->equalTo($end))->toBeTrue()
        ->and($renewals[0]->status)->toBe('unpaid')
        ->and(DB::table('billing_runs')->where('job', 'renewals')->count())->toBe(2);
    Notification::assertSentOnDemand(InvoiceIssued::class);

    // With credit on the account, the customer pays from the balance in one call; the period advances once.
    billCredit($this->c['org'], 10_000_000);
    $this->c = billFresh($this->c);
    $this->postJson(billPortal($this->c, "invoices/{$renewals[0]->id}/pay"), ['method' => 'wallet', 'return_url' => 'http://localhost:3000/x'], billH($this->c))->assertOk();
    $sub->refresh();
    expect($renewals[0]->refresh()->status)->toBe('paid')
        ->and($sub->current_period_start->equalTo($end))->toBeTrue()
        ->and($sub->current_period_end->greaterThan($end))->toBeTrue();
    app(SubscriptionEngine::class)->invoicePaid($renewals[0]->refresh()); // replayed settlement
    expect($sub->refresh()->current_period_start->equalTo($end))->toBeTrue();

    // Next cycle: with auto-pay on and credit available, the run settles it without the customer.
    $this->travelTo($sub->current_period_end->subDays(6));
    $runner->run();
    $next = Invoice::query()->where(['subscription_id' => $sub->id, 'kind' => 'renewal'])->latest('issued_at')->first();
    expect($next->id)->not->toBe($renewals[0]->id)->and($next->status)->toBe('paid');
    billAssertBooksBalance();
});

it('reminds once per milestone, marks overdue, suspends after grace, and reinstates on payment', function () {
    config(['nelsis.billing.grace_days' => 5, 'nelsis.billing.terminate_after_days' => 20]);
    $sub = billSubscription($this->c);
    $this->travelTo($sub->current_period_end->subDays(6));
    $invoice = app(SubscriptionEngine::class)->renew($sub->id, CarbonImmutable::now());
    $due = $invoice->due_at;
    Notification::fake(); // count reminders only

    $this->travelTo($due->subDays(3)->addHour());
    app(Dunning::class)->run();
    app(Dunning::class)->run();
    Notification::assertSentOnDemandTimes(InvoiceIssued::class, 1);
    expect(DB::table('invoice_reminders')->where('invoice_id', $invoice->id)->pluck('kind')->sort()->values()->all())->toBe(['before_3', 'before_7']);

    $this->travelTo($due->addDay()->addHour());
    app(Dunning::class)->run();
    expect($invoice->refresh()->status)->toBe('overdue')->and($sub->refresh()->status)->toBe('past_due');

    $this->travelTo($due->addDays(4));
    app(Dunning::class)->run();
    expect($sub->refresh()->status)->toBe('past_due'); // still in grace

    $this->travelTo($due->addDays(6));
    app(Dunning::class)->run();
    expect($sub->refresh()->status)->toBe('suspended')
        ->and(DB::table('services')->where('id', $sub->service_id)->value('status'))->toBe('suspended')
        ->and(DB::table('provisioning_jobs')->where(['service_id' => $sub->service_id, 'action' => 'suspend'])->count())->toBe(1);

    // Paying reinstates the service and queues an unsuspend job for staff.
    billCredit($this->c['org'], 10_000_000);
    $this->c = billFresh($this->c);
    $this->postJson(billPortal($this->c, "invoices/{$invoice->id}/pay"), ['method' => 'wallet', 'return_url' => 'http://localhost:3000/x'], billH($this->c))->assertOk();
    expect($sub->refresh()->status)->toBe('active')
        ->and(DB::table('services')->where('id', $sub->service_id)->value('status'))->toBe('active')
        ->and(DB::table('provisioning_jobs')->where(['service_id' => $sub->service_id, 'action' => 'unsuspend'])->count())->toBe(1);
    billAssertBooksBalance();
});

it('queues termination for staff confirmation and never deletes anything itself', function () {
    config(['nelsis.billing.grace_days' => 1, 'nelsis.billing.terminate_after_days' => 10]);
    $sub = billSubscription($this->c);
    $this->travelTo($sub->current_period_end->subDays(6));
    $invoice = app(SubscriptionEngine::class)->renew($sub->id, CarbonImmutable::now());
    $this->travelTo($invoice->due_at->addDays(2));
    app(Dunning::class)->run(); // overdue, then suspended once the one-day grace has passed
    expect($sub->refresh()->status)->toBe('suspended');
    $this->travelTo($invoice->due_at->addDays(10));
    app(Dunning::class)->run();
    expect(DB::table('provisioning_jobs')->where(['service_id' => $sub->service_id, 'action' => 'terminate'])->count())->toBe(0); // counted from suspension
    $this->travelTo($invoice->due_at->addDays(13));
    app(Dunning::class)->run();
    app(Dunning::class)->run();
    $job = DB::table('provisioning_jobs')->where(['service_id' => $sub->service_id, 'action' => 'terminate'])->get();
    expect($job)->toHaveCount(1)->and($job[0]->status)->not->toBe('completed')
        ->and(DB::table('services')->where('id', $sub->service_id)->value('status'))->not->toBe('terminated');
});

it('prorates upgrades (charged, applied on payment) and downgrades (scheduled or credited)', function () {
    $sub = billSubscription($this->c);
    $this->travelTo($sub->current_period_start->addDays(10));
    $vps4 = ordPlan('vps', 'vps-4');
    $vps1 = ordPlan('vps', 'vps-1');
    $this->c = billFresh($this->c);

    $preview = $this->postJson(billPortal($this->c, "subscriptions/{$sub->id}/change-preview"), ['plan_id' => $vps4], ordH($this->c))->assertOk()->json('data');
    expect($preview['direction'])->toBe('upgrade')->and($preview['charge_minor'])->toBeGreaterThan(0)
        ->and($preview['charge_minor'])->toBeLessThan($preview['new_minor'] - $preview['current_minor']);

    // A stale confirmation that would charge more than reviewed is refused.
    $this->postJson(billPortal($this->c, "subscriptions/{$sub->id}/change"), ['plan_id' => $vps4, 'when' => 'now', 'expected_charge_minor' => $preview['charge_minor'] - 1], billH($this->c))
        ->assertStatus(409)->assertJsonPath('code', 'subscription.charge_changed');
    $key = Str::random(32);
    $change = $this->postJson(billPortal($this->c, "subscriptions/{$sub->id}/change"), ['plan_id' => $vps4, 'when' => 'now', 'expected_charge_minor' => $preview['charge_minor']], ordH($this->c, ['Idempotency-Key' => $key]))
        ->assertOk()->assertJsonPath('data.applied', false)->json('data');
    $this->postJson(billPortal($this->c, "subscriptions/{$sub->id}/change"), ['plan_id' => $vps4, 'when' => 'now', 'expected_charge_minor' => $preview['charge_minor']], ordH($this->c, ['Idempotency-Key' => $key]))
        ->assertHeader('Idempotent-Replayed', 'true');
    expect(Invoice::query()->where(['subscription_id' => $sub->id, 'kind' => 'proration'])->count())->toBe(1)
        ->and(DB::table('services')->where('id', $sub->service_id)->value('plan_id'))->not->toBe($vps4);

    billCredit($this->c['org'], 10_000_000);
    $this->postJson(billPortal($this->c, "invoices/{$change['invoice']['id']}/pay"), ['method' => 'wallet', 'return_url' => 'http://localhost:3000/x'], billH($this->c))->assertOk();
    expect(DB::table('services')->where('id', $sub->service_id)->value('plan_id'))->toBe($vps4)
        ->and(MoneyMathMinor($sub->refresh()))->toBe($preview['new_minor']);

    // Downgrade at period end: scheduled; the renewal is priced at the new plan.
    $down = $this->postJson(billPortal($this->c, "subscriptions/{$sub->id}/change"), ['plan_id' => $vps1, 'when' => 'period_end', 'expected_charge_minor' => 0], billH($this->c))->assertOk()->json('data');
    expect($down['applied'])->toBeFalse();
    $detail = $this->getJson(billPortal($this->c, "subscriptions/{$sub->id}"), ordH($this->c))->assertOk()->json('data');
    expect($detail['schedules'])->toHaveCount(1)->and($detail['schedules'][0]['action'])->toBe('change_plan');

    $this->travelTo($sub->current_period_end->subDays(5));
    $renewal = app(SubscriptionEngine::class)->renew($sub->id, CarbonImmutable::now());
    $this->c = billFresh($this->c);
    $vps1Price = $this->postJson(billPortal($this->c, "subscriptions/{$sub->id}/change-preview"), ['plan_id' => $vps1], ordH($this->c))->json('data.new_minor');
    expect(MoneyMath::toMinor($renewal->subtotal))->toBeLessThanOrEqual($vps1Price);

    // The customer can withdraw the pending downgrade before it applies.
    $this->deleteJson(billPortal($this->c, "subscriptions/{$sub->id}/schedules/{$down['schedule_id']}"), [], ordH($this->c))->assertNoContent();
    billAssertBooksBalance();
});

function MoneyMathMinor(Subscription $s): int
{
    return MoneyMath::toMinor($s->amount);
}

it('accrues hourly usage idempotently with catch-up and invoices each closed month once', function () {
    $sub = billSubscription($this->c);
    $start = CarbonImmutable::parse('2027-03-31 20:00:00', 'UTC'); // 02:00 on 1 April in Dhaka
    $sub->forceFill(['billing_model' => 'hourly_arrears', 'current_period_start' => $start, 'current_period_end' => $start->addMonth()])->save();

    $this->travelTo($start->addHours(5)->addMinutes(20));
    $usage = app(UsageBilling::class);
    expect($usage->accrueHourly())->toBe(5)->and($usage->accrueHourly())->toBe(0);
    $this->travelTo($start->addHours(30));
    expect($usage->accrueHourly())->toBe(25); // catches up the missed hours

    // A metered extra, recorded twice with the same key, counts once.
    $sub->refresh();
    $usage->record($sub, 'backup_gb', '40', $start, $start->addDay(), 'staff', 'bk-1');
    $usage->record($sub, 'backup_gb', '40', $start, $start->addDay(), 'staff', 'bk-1');
    expect(DB::table('usage_records')->where(['subscription_id' => $sub->id, 'metric' => 'backup_gb'])->count())->toBe(1);
    expect(fn () => DB::transaction(fn () => DB::table('usage_records')->where('subscription_id', $sub->id)->update(['quantity' => 99])))->toThrow(QueryException::class);

    // April closes at Dhaka midnight (30 April 18:00 UTC): only April's hours are on the invoice.
    $this->travelTo(CarbonImmutable::parse('2027-04-30 17:00:00', 'UTC'));
    expect($usage->invoiceClosedMonths()['invoiced'])->toBe(0);
    $this->travelTo(CarbonImmutable::parse('2027-05-01 01:00:00', 'UTC'));
    $usage->accrueHourly();
    $first = $usage->invoiceClosedMonths();
    $usage->invoiceClosedMonths();
    $inv = Invoice::query()->where(['subscription_id' => $sub->id, 'kind' => 'usage'])->get();
    expect($inv)->toHaveCount(1)->and($first['invoiced'])->toBe(1);
    $hoursLine = $inv[0]->lines()->where('description', 'ilike', '%hour%')->first();
    // 1 April 02:00 Dhaka .. 1 May 00:00 Dhaka, capped by the 72-hour catch-up = accrued hours, all inside April.
    expect((float) $hoursLine->quantity)->toBe((float) DB::table('usage_records')->where(['subscription_id' => $sub->id, 'metric' => UsageBilling::HOURS])
        ->where('period_end', '<=', CarbonImmutable::parse('2027-04-30 18:00:00', 'UTC'))->sum('quantity'))
        ->and(DB::table('usage_records')->where(['subscription_id' => $sub->id, 'metric' => UsageBilling::HOURS])->where('period_end', '<=', CarbonImmutable::parse('2027-04-30 18:00:00', 'UTC'))->whereNull('invoice_id')->count())->toBe(0)
        // Usage with no metered price is reported for staff, never billed at a guessed price.
        ->and(implode(' ', $first['unpriced']))->toContain('backup_gb')
        ->and(DB::table('usage_records')->where(['subscription_id' => $sub->id, 'metric' => 'backup_gb'])->value('invoice_id'))->toBeNull()
        ->and(DB::table('usage_records')->where('subscription_id', $sub->id)->where('period_start', '>=', CarbonImmutable::parse('2027-04-30 18:00:00', 'UTC'))->whereNotNull('invoice_id')->count())->toBe(0);
    billAssertBooksBalance();
});

it('adds funds through a deposit invoice that credits the wallet only after verified payment', function () {
    $key = Str::random(32);
    $body = ['currency' => 'BDT', 'amount_minor' => 250000, 'method' => 'sandbox', 'return_url' => 'http://localhost:3000/account/billing/wallet'];
    $res = $this->postJson(billPortal($this->c, 'wallet/deposits'), $body, ordH($this->c, ['Idempotency-Key' => $key]))->assertOk();
    $this->postJson(billPortal($this->c, 'wallet/deposits'), $body, ordH($this->c, ['Idempotency-Key' => $key]))->assertHeader('Idempotent-Replayed', 'true');
    expect(Invoice::query()->where(['organization_id' => $this->c['org']->id, 'kind' => 'deposit'])->count())->toBe(1)
        ->and(DB::table('wallets')->where('organization_id', $this->c['org']->id)->value('balance'))->toBeNull();

    $this->postJson(billPortal($this->c, 'wallet/deposits'), ['amount_minor' => 100] + $body, billH($this->c))->assertStatus(422); // below the minimum
    $this->postJson(billPortal($this->c, 'wallet/deposits'), ['method' => 'wallet'] + $body, billH($this->c))->assertStatus(422);

    ordSandbox($res->json('data.next.url'), 'approve')->assertOk();
    $invoiceId = $res->json('data.invoice.id');
    $this->postJson(billPortal($this->c, "invoices/{$invoiceId}/payments/{$res->json('data.payment.id')}/check"), [], ordH($this->c))->assertOk()->assertJsonPath('data.invoice.status', 'paid');
    expect((string) DB::table('wallets')->where(['organization_id' => $this->c['org']->id, 'currency' => 'BDT'])->value('balance'))->toBe('2500.0000');
    $tax = Invoice::query()->find($invoiceId)->tax_total;
    expect($tax->isZero())->toBeTrue();
    billAssertBooksBalance();
});

it('runs recurring invoice templates once per period and catches up missed runs', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-10 06:00', 'UTC'));
    $staff = ordStaff('billing');
    $t = $this->postJson(api('staff/billing/recurring'), ['organization_id' => $this->c['org']->id, 'name' => 'Managed support retainer', 'currency' => 'BDT',
        'interval' => 'monthly', 'anchor_day' => 12, 'timezone' => 'Asia/Dhaka', 'due_days' => 7,
        'lines' => [['description' => 'Managed support', 'quantity' => 1, 'unit_amount' => 5000]]], $staff['h'])->assertCreated()->json('data');

    $this->travelTo(CarbonImmutable::parse('2027-03-13 00:00', 'UTC')); // two runs due (12 Jan, 12 Feb) plus 12 March
    $runner = app(RecurringInvoices::class);
    expect($runner->runDue())->toBe(3)->and($runner->runDue())->toBe(0);
    $invoices = Invoice::query()->where('recurring_template_id', $t['id'])->orderBy('period_start')->get();
    expect($invoices)->toHaveCount(3)->and($invoices->pluck('kind')->unique()->all())->toBe(['recurring']);

    // Paused templates do not run, and resuming never back-bills.
    $this->patchJson(api("staff/billing/recurring/{$t['id']}"), ['active' => false], ordStaff('billing')['h'])->assertOk();
    $this->travelTo(CarbonImmutable::parse('2027-06-20 00:00', 'UTC'));
    expect($runner->runDue())->toBe(0);
    app('auth')->forgetGuards();
    $this->patchJson(api("staff/billing/recurring/{$t['id']}"), ['active' => true], ordStaff('billing')['h'])->assertOk();
    expect($runner->runDue())->toBe(0)->and(Invoice::query()->where('recurring_template_id', $t['id'])->count())->toBe(3);
    billAssertBooksBalance();
});

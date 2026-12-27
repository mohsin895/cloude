<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Services;

use App\Core\Exceptions\ApiException;
use App\Core\Support\Money\MoneyMath;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Services\BillingPolicy;
use App\Modules\Billing\Services\InvoiceService;
use App\Modules\Billing\Services\LedgerPoster;
use App\Modules\Companies\Models\Organization;
use App\Modules\Compute\Services\ComputeOperations;
use App\Modules\Hosting\Services\HostingOperations;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Pricing\Services\PriceBook;
use App\Modules\Provisioning\Models\ProvisioningJob;
use App\Modules\Provisioning\Models\Service;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Models\SubscriptionSchedule;
use App\Modules\Wallets\Models\Wallet;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Billed-in-advance subscriptions (monthly to triennial).
 *
 *  Periods are stored in UTC and follow the subscription's anchor day: a period starting on the 31st
 *  ends on the last day of shorter months and returns to the 31st afterwards (no drift).
 *
 *  renew()     issues the next period's invoice `renewal_lead_days` before the period ends — once:
 *              the invoice key is renewal:{subscription}:{period start}, and the subscription records
 *              the period it was invoiced for. Then it tries to pay it from the account balance.
 *  paid()      a renewal invoice was paid: the period advances (from the old end, so late payment
 *              never adds free time) and a suspended service is reinstated.
 *  schedules   plan changes and cancellations take effect at a set time; changes at the period end
 *              are already priced into the renewal invoice.
 *  changePlan  upgrades charge the prorated difference now (applied when paid); downgrades apply at
 *              the period end, or now with the unused difference credited to the account balance.
 */
final class SubscriptionEngine
{
    public const MONTHS = ['monthly' => 1, 'quarterly' => 3, 'semiannual' => 6, 'annual' => 12, 'biennial' => 24, 'triennial' => 36];

    public function __construct(
        private readonly InvoiceService $invoices,
        private readonly PaymentService $payments,
        private readonly PriceBook $prices,
        private readonly LedgerPoster $ledger,
    ) {}

    /** The end of the period that starts at $start, keeping the anchor day. */
    public static function periodEnd(CarbonImmutable $start, string $cycle, int $anchorDay): CarbonImmutable
    {
        $months = self::MONTHS[$cycle] ?? throw new \InvalidArgumentException("Cycle {$cycle} is not billed in advance.");
        $end = $start->utc()->addMonthsNoOverflow($months);

        return $end->setDate($end->year, $end->month, min($anchorDay, $end->daysInMonth));
    }

    public static function anchorDay(Subscription $sub): int
    {
        return (int) ($sub->created_at ?? $sub->current_period_start)->utc()->day;
    }

    /** @return array{invoiced:int, autopaid:int, skipped:int} */
    public function renewDue(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $stats = ['invoiced' => 0, 'autopaid' => 0, 'skipped' => 0];
        $horizon = $now->addDays(BillingPolicy::int('renewal_lead_days'));
        $due = Subscription::query()->where('billing_model', 'advance')->whereIn('status', ['active', 'past_due', 'suspended'])->where('auto_renew', true)
            ->where('current_period_end', '<=', $horizon)
            ->where(fn ($q) => $q->whereNull('renewal_invoiced_for')->orWhereColumn('renewal_invoiced_for', '<', 'current_period_end'))
            ->orderBy('current_period_end')->limit(500)->pluck('id');
        foreach ($due as $id) {
            $invoice = $this->renew((string) $id, $now);
            if (! $invoice) {
                $stats['skipped']++;

                continue;
            }
            $stats['invoiced']++;
            if (Organization::query()->whereKey($invoice->organization_id)->value('auto_pay_from_wallet') && $this->payments->autoPayFromWallet($invoice)) {
                $stats['autopaid']++;
            }
        }

        return $stats;
    }

    public function renew(string $subscriptionId, CarbonImmutable $now): ?Invoice
    {
        return DB::transaction(function () use ($subscriptionId, $now) {
            /** @var Subscription|null $sub */
            $sub = Subscription::query()->whereKey($subscriptionId)->lockForUpdate()->first();
            if (! $sub || ($sub->renewal_invoiced_for && $sub->renewal_invoiced_for->greaterThanOrEqualTo($sub->current_period_end))) {
                return null;
            }
            $start = $sub->current_period_end;
            if ($sub->cancel_at && $sub->cancel_at->lessThanOrEqualTo($start)) {
                return null; // ends at the period end: nothing to renew
            }
            $end = self::periodEnd($start, $sub->cycle, self::anchorDay($sub));
            $service = Service::query()->find($sub->service_id);
            $org = Organization::query()->findOrFail($sub->organization_id);
            $change = SubscriptionSchedule::query()->where(['subscription_id' => $sub->id, 'action' => 'change_plan', 'status' => 'pending'])
                ->where('effective_at', '<=', $start)->first();
            $amount = $change ? MoneyMath::of((string) $change->payload['amount'], $sub->currency) : $sub->amount;
            $planId = $change ? (string) $change->payload['plan_id'] : (string) ($sub->plan_id ?? $service?->plan_id);
            $plan = DB::table('plans as pl')->join('products as p', 'p.id', '=', 'pl.product_id')->where('pl.id', $planId)->first(['pl.name', 'p.name as product', 'p.kind', 'p.tax_class']);

            $invoice = $this->invoices->draft($org, $sub->currency, [
                'kind' => 'renewal', 'idempotency_key' => 'renewal:'.$sub->id.':'.$start->utc()->format('Y-m-d\TH:i:s\Z'),
                'subscription_id' => $sub->id, 'period_start' => $start, 'period_end' => $end,
            ]);
            if ($invoice->status === 'draft' && $invoice->lines()->doesntExist()) {
                $this->invoices->addLine($invoice, [
                    'kind' => 'plan', 'description' => trim(($plan->product ?? 'Service').' — '.($plan->name ?? '').($service?->label ? " ({$service->label})" : '')),
                    'unit_amount' => $amount, 'tax_class' => $plan->tax_class ?? 'standard', 'period_start' => $start, 'period_end' => $end,
                    'service_id' => $sub->service_id, 'subscription_id' => $sub->id, 'revenue_account' => InvoiceService::REVENUE[$plan->kind ?? 'service'] ?? '4300',
                ]);
            }
            $issued = $this->invoices->issue($invoice, $start->lessThan($now) ? $now->addDays(BillingPolicy::int('due_days')) : $start);
            $sub->forceFill(['renewal_invoiced_for' => $start])->save();
            $this->log($sub, 'renewal.invoiced', ['invoice_id' => $issued->id, 'number' => $issued->number, 'period_start' => $start->toIso8601String(), 'period_end' => $end->toIso8601String()]);

            return $issued;
        });
    }

    /** A renewal or proration invoice was settled. Idempotent. */
    public function invoicePaid(Invoice $invoice): void
    {
        DB::transaction(function () use ($invoice) {
            /** @var Subscription|null $sub */
            $sub = Subscription::query()->whereKey($invoice->subscription_id)->lockForUpdate()->first();
            if (! $sub) {
                return;
            }
            if ($invoice->kind === 'renewal' && $invoice->period_start && $invoice->period_end && $sub->current_period_end->equalTo($invoice->period_start)) {
                $change = SubscriptionSchedule::query()->where(['subscription_id' => $sub->id, 'action' => 'change_plan', 'status' => 'pending'])
                    ->where('effective_at', '<=', $invoice->period_start)->first();
                if ($change) {
                    $this->applyChange($sub, $change, 'Applied at renewal');
                }
                $sub->forceFill([
                    'current_period_start' => $invoice->period_start, 'current_period_end' => $invoice->period_end, 'next_due_at' => $invoice->period_end,
                ])->save(); // a suspended or past-due subscription is reinstated below, once nothing is overdue
                $this->log($sub, 'renewal.paid', ['invoice_id' => $invoice->id, 'period_end' => $invoice->period_end->toIso8601String()]);
            }
            if ($invoice->kind === 'proration') {
                $change = SubscriptionSchedule::query()->where(['subscription_id' => $sub->id, 'action' => 'change_plan', 'status' => 'pending'])
                    ->where('payload->invoice_id', $invoice->id)->first();
                if ($change) {
                    $this->applyChange($sub, $change, 'Upgrade paid');
                }
            }
            if ($sub->status === 'suspended' || $sub->status === 'past_due') {
                $stillOverdue = Invoice::query()->where('subscription_id', $sub->id)->where('status', 'overdue')->exists();
                if (! $stillOverdue) {
                    $this->reinstate($sub);
                }
            }
        });
    }

    /** Apply pending schedules whose time has come (cancellations; plan changes not tied to a payment). */
    public function applySchedules(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        $n = 0;
        foreach (SubscriptionSchedule::query()->where('status', 'pending')->where('effective_at', '<=', $now)->orderBy('effective_at')->limit(500)->get() as $schedule) {
            DB::transaction(function () use ($schedule, &$n) {
                $s = SubscriptionSchedule::query()->whereKey($schedule->id)->lockForUpdate()->first();
                $sub = $s ? Subscription::query()->whereKey($s->subscription_id)->lockForUpdate()->first() : null;
                if (! $s || $s->status !== 'pending' || ! $sub) {
                    return;
                }
                if ($s->action === 'cancel') {
                    $sub->forceFill(['status' => 'cancelled', 'cancelled_at' => now(), 'auto_renew' => false])->save();
                    $service = Service::query()->find($sub->service_id);
                    if ($service && in_array($service->status, ['active', 'suspended'], true)) {
                        $this->job($service, 'terminate', 'cancel:'.$s->id, ['reason' => 'Cancelled at the end of the paid period']);
                    }
                    $s->forceFill(['status' => 'applied', 'applied_at' => now(), 'result' => 'Subscription ended; termination queued for staff.'])->save();
                    $this->log($sub, 'subscription.cancelled', ['schedule_id' => $s->id]);
                    $n++;
                } elseif ($s->action === 'change_plan' && empty($s->payload['invoice_id'])) {
                    // A change at the period end is applied when the renewal is paid; if the period has
                    // already rolled over (paid earlier), apply it now.
                    if ($sub->current_period_start->greaterThanOrEqualTo($s->effective_at)) {
                        $this->applyChange($sub, $s, 'Applied at the scheduled time');
                        $n++;
                    }
                }
            });
        }

        return $n;
    }

    /**
     * @return array{direction:'upgrade'|'downgrade'|'same', current_minor:int, new_minor:int, currency:string, cycle:string, period_end:string,
     *               fraction:string, charge_minor:int, credit_minor:int, plan:array{id:string, name:string}, price_id:string}
     */
    public function previewChange(Subscription $sub, string $planId, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        if ($sub->billing_model !== 'advance' || ! in_array($sub->status, ['active'], true)) {
            throw ApiException::make('subscription.change_unavailable', 'Only active, prepaid subscriptions can change plan. Pay any overdue invoice first.', 409);
        }
        $service = Service::query()->findOrFail($sub->service_id);
        $plan = DB::table('plans')->where(['id' => $planId, 'status' => 'active'])->first(['id', 'name', 'product_id']);
        if (! $plan || $plan->product_id !== $service->product_id || $plan->id === ($sub->plan_id ?? $service->plan_id)) {
            throw ApiException::make('subscription.plan_invalid', 'Choose another plan of the same product.', 422);
        }
        $country = Organization::query()->whereKey($sub->organization_id)->value('country_code');
        $price = $this->prices->planPrice($planId, $sub->cycle, $sub->currency, $this->prices->regionForCountry($country)?->id);
        if (! $price) {
            throw ApiException::make('subscription.price_missing', "That plan has no {$sub->cycle} price in {$sub->currency}.", 422);
        }
        $new = MoneyMath::of((string) $price->amount, $sub->currency);
        $total = $sub->current_period_end->getTimestamp() - $sub->current_period_start->getTimestamp();
        $left = max(0, $sub->current_period_end->getTimestamp() - $now->getTimestamp());
        $fraction = $total > 0 ? BigDecimal::of($left)->dividedBy($total, 6, RoundingMode::HalfUp) : BigDecimal::zero();
        $diff = $new->minus($sub->amount);
        $prorated = MoneyMath::rounded($diff->abs()->multipliedBy($fraction, RoundingMode::HalfUp));

        return [
            'direction' => $diff->isPositive() ? 'upgrade' : ($diff->isNegative() ? 'downgrade' : 'same'),
            'current_minor' => MoneyMath::toMinor($sub->amount), 'new_minor' => MoneyMath::toMinor($new), 'currency' => $sub->currency, 'cycle' => $sub->cycle,
            'period_end' => $sub->current_period_end->toIso8601String(), 'fraction' => (string) $fraction,
            'charge_minor' => $diff->isPositive() ? MoneyMath::toMinor($prorated) : 0, 'credit_minor' => $diff->isNegative() ? MoneyMath::toMinor($prorated) : 0,
            'plan' => ['id' => $plan->id, 'name' => $plan->name], 'price_id' => $price->id,
        ];
    }

    /**
     * @param  'now'|'period_end'  $when  downgrades only; upgrades always take effect when paid
     * @return array{schedule: SubscriptionSchedule, invoice: ?Invoice, applied: bool}
     */
    public function changePlan(Subscription $sub, string $planId, string $when, ?Authenticatable $actor, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();

        return DB::transaction(function () use ($sub, $planId, $when, $actor, $now) {
            $sub = Subscription::query()->whereKey($sub->id)->lockForUpdate()->firstOrFail();
            $p = $this->previewChange($sub, $planId, $now);
            SubscriptionSchedule::query()->where(['subscription_id' => $sub->id, 'action' => 'change_plan', 'status' => 'pending'])
                ->update(['status' => 'cancelled', 'result' => 'Replaced by a newer plan change.', 'updated_at' => now()]);
            $payload = ['plan_id' => $planId, 'price_id' => $p['price_id'], 'amount' => (string) MoneyMath::fromMinor($p['new_minor'], $sub->currency)->getAmount(), 'preview' => $p];
            $base = ['subscription_id' => $sub->id, 'action' => 'change_plan', 'status' => 'pending',
                'requested_by_type' => $actor instanceof Model ? $actor->getMorphClass() : null, 'requested_by_id' => $actor instanceof Model ? $actor->getKey() : null];

            if ($p['direction'] === 'upgrade' && $p['charge_minor'] > 0) {
                $org = Organization::query()->findOrFail($sub->organization_id);
                $n = SubscriptionSchedule::query()->where(['subscription_id' => $sub->id, 'action' => 'change_plan'])->count() + 1;
                $invoice = $this->invoices->draft($org, $sub->currency, ['kind' => 'proration', 'subscription_id' => $sub->id,
                    'idempotency_key' => 'proration:'.$sub->id.':'.$n, 'period_start' => $now, 'period_end' => $sub->current_period_end]);
                $product = DB::table('plans as pl')->join('products as p', 'p.id', '=', 'pl.product_id')->where('pl.id', $planId)->first(['p.kind', 'p.tax_class']);
                $this->invoices->addLine($invoice, ['kind' => 'proration', 'description' => "Upgrade to {$p['plan']['name']} for the rest of the current period",
                    'unit_amount' => MoneyMath::fromMinor($p['charge_minor'], $sub->currency), 'tax_class' => $product->tax_class ?? 'standard',
                    'period_start' => $now, 'period_end' => $sub->current_period_end, 'service_id' => $sub->service_id, 'subscription_id' => $sub->id,
                    'revenue_account' => InvoiceService::REVENUE[$product->kind ?? 'service'] ?? '4300']);
                $issued = $this->invoices->issue($invoice, $now->addDays(1));
                $schedule = SubscriptionSchedule::query()->create($base + ['effective_at' => $now, 'payload' => $payload + ['invoice_id' => $issued->id]]);
                $this->log($sub, 'plan_change.requested', ['schedule_id' => $schedule->id, 'invoice_id' => $issued->id, 'direction' => 'upgrade']);

                return ['schedule' => $schedule, 'invoice' => $issued, 'applied' => false];
            }
            if ($p['direction'] === 'downgrade' && $when === 'period_end') {
                $schedule = SubscriptionSchedule::query()->create($base + ['effective_at' => $sub->current_period_end, 'payload' => $payload]);
                $this->log($sub, 'plan_change.scheduled', ['schedule_id' => $schedule->id, 'effective_at' => $sub->current_period_end->toIso8601String()]);

                return ['schedule' => $schedule, 'invoice' => null, 'applied' => false];
            }
            $schedule = SubscriptionSchedule::query()->create($base + ['effective_at' => $now, 'payload' => $payload]);
            if ($p['credit_minor'] > 0) {
                $amount = MoneyMath::fromMinor($p['credit_minor'], $sub->currency);
                $wallet = Wallet::query()->where(['organization_id' => $sub->organization_id, 'currency' => $sub->currency])->lockForUpdate()->first()
                    ?? Wallet::query()->create(['organization_id' => $sub->organization_id, 'currency' => $sub->currency, 'balance' => '0', 'status' => 'active']);
                $this->ledger->post('proration.credit', $sub->currency, [['account' => '4900', 'debit' => $amount], ['account' => '2000', 'credit' => $amount, 'wallet_id' => $wallet->id]],
                    'proration.credit:'.$schedule->id, "Unused time credited after downgrade to {$p['plan']['name']}", $schedule, $sub->organization_id);
                $wallet->forceFill(['balance' => MoneyMath::toDecimalString($wallet->balance->plus($amount))])->save();
            }
            $this->applyChange($sub, $schedule, $p['credit_minor'] > 0 ? 'Downgraded now; unused time credited' : 'Changed now');

            return ['schedule' => $schedule->refresh(), 'invoice' => null, 'applied' => true];
        });
    }

    /** Services of overdue renewals beyond the grace period are suspended (a staff job is queued). */
    public function suspend(Subscription $sub, string $reason): void
    {
        if ($sub->status === 'suspended') {
            return;
        }
        $sub->forceFill(['status' => 'suspended', 'suspended_at' => now()])->save();
        $service = Service::query()->find($sub->service_id);
        if ($service && $service->status === 'active') {
            $service->forceFill(['status' => 'suspended', 'suspension_reason' => $reason])->save();
            $this->job($service, 'suspend', 'nonpayment:'.$sub->id.':'.$sub->current_period_end->getTimestamp(), ['reason' => $reason]);
        }
        $this->log($sub, 'subscription.suspended', ['reason' => $reason]);
    }

    public function reinstate(Subscription $sub): void
    {
        $wasSuspended = $sub->status === 'suspended';
        $sub->forceFill(['status' => 'active', 'suspended_at' => null, 'past_due_at' => null, 'grace_until' => null])->save();
        $service = Service::query()->find($sub->service_id);
        if ($wasSuspended && $service && $service->status === 'suspended' && $service->suspension_reason === 'overdue') {
            $service->forceFill(['status' => 'active', 'suspension_reason' => null])->save();
            $this->job($service, 'unsuspend', 'reinstate:'.$sub->id.':'.now()->getTimestamp(), ['reason' => 'Overdue invoice paid']);
        }
        $this->log($sub, 'subscription.reinstated', []);
    }

    private function applyChange(Subscription $sub, SubscriptionSchedule $s, string $result): void
    {
        $sub->forceFill(['plan_id' => $s->payload['plan_id'], 'plan_price_id' => $s->payload['price_id'], 'amount' => (string) $s->payload['amount']])->save();
        $service = Service::query()->find($sub->service_id);
        if ($service) {
            $service->forceFill(['plan_id' => $s->payload['plan_id']])->save();
            $this->job($service, 'resize', 'change:'.$s->id, ['plan_id' => $s->payload['plan_id']]);
        }
        $s->forceFill(['status' => 'applied', 'applied_at' => now(), 'result' => $result])->save();
        $this->log($sub, 'plan_change.applied', ['schedule_id' => $s->id, 'plan_id' => $s->payload['plan_id']]);
    }

    /** Provider actions wait for staff until an adapter automates them. */
    private function job(Service $service, string $action, string $key, array $request): void
    {
        $job = ProvisioningJob::query()->firstOrCreate(['idempotency_key' => "service:{$service->id}:{$action}:{$key}"], [
            'service_id' => $service->id, 'action' => $action, 'status' => 'queued', 'attempts' => 0, 'request' => $request + ['mode' => 'manual'],
        ]);
        // Hosting accounts on a panel server are suspended/unsuspended/resized at the panel automatically
        // (Phase 09). Termination always stays a staff-confirmed job.
        if ($job->wasRecentlyCreated) {
            app(HostingOperations::class)->fromProvisioningJob($job);
            if ($job->fresh()?->status === 'queued') {
                app(ComputeOperations::class)->fromProvisioningJob($job); // VPS/VDS/GPU servers (Phase 10)
            }
        }
    }

    private function log(Subscription $sub, string $type, array $payload): void
    {
        DB::table('subscription_events')->insert(['id' => strtolower((string) Str::ulid()), 'subscription_id' => $sub->id, 'type' => $type,
            'payload' => json_encode($payload), 'created_at' => now(), 'updated_at' => now()]);
    }
}

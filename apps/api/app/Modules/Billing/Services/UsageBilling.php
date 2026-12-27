<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services;

use App\Core\Exceptions\ApiException;
use App\Core\Support\Money\MoneyMath;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\MeteredPrice;
use App\Modules\Billing\Models\UsageRecord;
use App\Modules\Companies\Models\Organization;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Subscriptions\Models\Subscription;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Hourly servers and metered usage, billed monthly in arrears.
 *
 *  accrueHourly()  one `instance_hours` record per started hour of an active hourly service, keyed
 *                  hourly:{subscription}:{hour start, UTC}; re-running (or catching up after downtime)
 *                  never counts an hour twice. Suspended services do not accrue.
 *  record()        usage reported by a provider or staff, with the caller's idempotency key.
 *  invoiceMonth()  for each subscription with unbilled usage in a closed calendar month (month
 *                  boundaries in the billing timezone), one invoice keyed usage:{subscription}:{YYYY-MM}.
 *                  Hours are priced at the subscription's hourly rate; other metrics by the plan's
 *                  metered price (minus the included quantity). Usage without a price is left unbilled
 *                  and reported, never guessed.
 */
final class UsageBilling
{
    public const HOURS = 'instance_hours';

    private const MAX_CATCH_UP_HOURS = 72;

    public function __construct(private readonly InvoiceService $invoices, private readonly PaymentService $payments) {}

    public function accrueHourly(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        $until = $now->utc()->startOfHour();
        $count = 0;
        $subs = Subscription::query()->where('billing_model', 'hourly_arrears')->where('status', 'active')
            ->whereExists(fn ($q) => $q->from('services')->whereColumn('services.id', 'subscriptions.service_id')->where('services.status', 'active'))->get();
        foreach ($subs as $sub) {
            $last = DB::table('usage_records')->where(['subscription_id' => $sub->id, 'metric' => self::HOURS])->max('period_end');
            $from = $last ? CarbonImmutable::parse((string) $last)->utc() : $sub->current_period_start->utc()->startOfHour();
            $from = $from->max($until->subHours(self::MAX_CATCH_UP_HOURS));
            $rows = [];
            for ($h = $from; $h->lessThan($until); $h = $h->addHour()) {
                $rows[] = ['id' => strtolower((string) Str::ulid()), 'subscription_id' => $sub->id, 'organization_id' => $sub->organization_id,
                    'metric' => self::HOURS, 'quantity' => '1', 'period_start' => $h, 'period_end' => $h->addHour(), 'source' => 'hourly_accrual',
                    'idempotency_key' => 'hourly:'.$sub->id.':'.$h->format('Y-m-d\TH'), 'recorded_at' => now(), 'created_at' => now(), 'updated_at' => now()];
            }
            foreach (array_chunk($rows, 200) as $chunk) {
                $count += DB::table('usage_records')->insertOrIgnore($chunk);
            }
        }

        return $count;
    }

    public function record(Subscription $sub, string $metric, string $quantity, CarbonImmutable $start, CarbonImmutable $end, string $source, string $key): UsageRecord
    {
        if (! preg_match('/^[a-z][a-z0-9_]{1,47}$/', $metric) || BigDecimal::of($quantity)->isNegative() || ! $end->greaterThan($start)) {
            throw ApiException::make('usage.invalid', 'Usage needs a metric name, a non-negative quantity and a period that ends after it starts.', 422);
        }
        $existing = UsageRecord::query()->where('idempotency_key', $key)->first();
        if ($existing) {
            if ($existing->subscription_id !== $sub->id || BigDecimal::of((string) $existing->quantity)->compareTo($quantity) !== 0) {
                throw ApiException::make('usage.key_reused', 'That idempotency key was already used for different usage.', 409);
            }

            return $existing;
        }

        return UsageRecord::query()->create(['subscription_id' => $sub->id, 'organization_id' => $sub->organization_id, 'metric' => $metric, 'quantity' => $quantity,
            'period_start' => $start, 'period_end' => $end, 'source' => $source, 'idempotency_key' => $key, 'recorded_at' => now()]);
    }

    /** @return array{invoiced:int, unpriced:list<string>} */
    public function invoiceClosedMonths(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $monthStart = $now->setTimezone(InvoiceNumberAllocator::timezone())->startOfMonth()->utc();
        $subs = DB::table('usage_records')->whereNull('invoice_id')->where('period_end', '<=', $monthStart)->distinct()->pluck('subscription_id');
        $out = ['invoiced' => 0, 'unpriced' => []];
        foreach ($subs as $subId) {
            $first = CarbonImmutable::parse((string) DB::table('usage_records')->where('subscription_id', $subId)->whereNull('invoice_id')->min('period_start'))
                ->setTimezone(InvoiceNumberAllocator::timezone())->startOfMonth();
            for ($m = $first; $m->utc()->lessThan($monthStart); $m = $m->addMonthNoOverflow()->startOfMonth()) {
                $r = $this->invoiceMonth((string) $subId, $m);
                $out['invoiced'] += $r['invoice'] ? 1 : 0;
                array_push($out['unpriced'], ...$r['unpriced']);
            }
        }

        return $out;
    }

    /** @return array{invoice: ?Invoice, unpriced: list<string>} */
    public function invoiceMonth(string $subscriptionId, CarbonImmutable $monthLocal): array
    {
        return DB::transaction(function () use ($subscriptionId, $monthLocal) {
            $sub = Subscription::query()->whereKey($subscriptionId)->lockForUpdate()->firstOrFail();
            $start = $monthLocal->startOfMonth()->utc();
            $end = $monthLocal->startOfMonth()->addMonthNoOverflow()->utc();
            $records = UsageRecord::query()->where('subscription_id', $sub->id)->whereNull('invoice_id')->where('period_start', '>=', $start)->where('period_end', '<=', $end)->get();
            if ($records->isEmpty()) {
                return ['invoice' => null, 'unpriced' => []];
            }
            $org = Organization::query()->findOrFail($sub->organization_id);
            $plan = DB::table('plans as pl')->join('products as p', 'p.id', '=', 'pl.product_id')->where('pl.id', $sub->plan_id)->first(['pl.name', 'p.name as product', 'p.kind', 'p.tax_class']);
            $label = $monthLocal->format('F Y');
            $invoice = $this->invoices->draft($org, $sub->currency, ['kind' => 'usage', 'subscription_id' => $sub->id,
                'idempotency_key' => 'usage:'.$sub->id.':'.$monthLocal->format('Y-m'), 'period_start' => $start, 'period_end' => $end]);
            if ($invoice->status !== 'draft') {
                return ['invoice' => $invoice, 'unpriced' => []];
            }
            $unpriced = [];
            $billed = [];
            foreach ($records->groupBy('metric') as $metric => $rows) {
                $qty = $rows->reduce(fn (BigDecimal $c, UsageRecord $r) => $c->plus((string) $r->quantity), BigDecimal::zero());
                if ($metric === self::HOURS) {
                    $unit = $sub->amount;
                    $desc = trim(($plan->product ?? 'Server').' — '.($plan->name ?? '').": {$qty} hours in {$label}");
                    $billQty = $qty;
                } else {
                    $price = MeteredPrice::query()->where(['plan_id' => $sub->plan_id, 'metric' => $metric, 'currency' => $sub->currency])
                        ->where('effective_from', '<=', $end)->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', $start))->orderByDesc('effective_from')->first();
                    if (! $price) {
                        $unpriced[] = "{$sub->id}:{$metric}";

                        continue;
                    }
                    $billQty = $qty->minus((string) $price->included_quantity);
                    $unit = $price->unit_amount;
                    $desc = "{$price->label}: {$qty} {$price->unit} in {$label}".(BigDecimal::of((string) $price->included_quantity)->isPositive() ? " ({$price->included_quantity} included)" : '');
                }
                $billed = array_merge($billed, $rows->pluck('id')->all());
                // Usage within the included quantity is still listed (at zero), so every record is accounted for.
                $charge = $billQty->isPositive() && $unit->isPositive();
                $this->invoices->addLine($invoice, ['kind' => 'usage', 'description' => $charge ? $desc : $desc.' — included in your plan',
                    'quantity' => $charge ? (string) $billQty->toScale(4, RoundingMode::Up) : ($qty->isPositive() ? (string) $qty->toScale(4, RoundingMode::Up) : '1'),
                    'unit_amount' => $charge ? $unit : MoneyMath::zero($sub->currency),
                    'tax_class' => $plan->tax_class ?? 'standard', 'period_start' => $start, 'period_end' => $end, 'service_id' => $sub->service_id,
                    'subscription_id' => $sub->id, 'revenue_account' => InvoiceService::REVENUE[$plan->kind ?? 'service'] ?? '4300']);
            }
            if ($invoice->lines()->doesntExist()) {
                $invoice->delete(); // only unpriced usage: left unbilled and reported

                return ['invoice' => null, 'unpriced' => $unpriced];
            }
            $issued = $this->invoices->issue($invoice);
            UsageRecord::query()->whereIn('id', $billed)->update(['invoice_id' => $issued->id, 'updated_at' => now()]);
            DB::afterCommit(function () use ($issued, $org) {
                if ($org->auto_pay_from_wallet) {
                    $this->payments->autoPayFromWallet($issued);
                }
            });

            return ['invoice' => $issued, 'unpriced' => $unpriced];
        });
    }

    /** Running total for the current month, for the portal. @return list<array{metric:string, quantity:string}> */
    public static function currentMonth(string $subscriptionId): array
    {
        $start = now()->setTimezone(InvoiceNumberAllocator::timezone())->startOfMonth()->utc();

        return DB::table('usage_records')->where('subscription_id', $subscriptionId)->whereNull('invoice_id')->where('period_start', '>=', $start)
            ->groupBy('metric')->selectRaw('metric, sum(quantity)::text as quantity')->get()->map(fn ($r) => ['metric' => (string) $r->metric, 'quantity' => (string) $r->quantity])->all();
    }
}

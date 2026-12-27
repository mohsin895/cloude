<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services;

use App\Modules\Subscriptions\Services\SubscriptionEngine;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Revenue figures from the books, not from estimates.
 *
 *  - Recognised revenue and tax come from posted ledger entries (revenue accounts net of discounts,
 *    refunds and credit notes), grouped by calendar month in the billing timezone.
 *  - MRR is the monthly-equivalent value of active and past-due subscriptions; hourly servers count at
 *    their last full month of usage.
 *  - Amounts stay in their own currency; totals in the reporting currency use staff-entered exchange
 *    rates, and anything without a rate is listed as unconverted instead of being guessed.
 */
final class RevenueAnalytics
{
    /** @return array<string, mixed> */
    public function overview(int $months = 12, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $tz = InvoiceNumberAllocator::timezone();
        $reporting = (string) config('nelsis.billing.reporting_currency');
        $from = $now->setTimezone($tz)->startOfMonth()->subMonthsNoOverflow($months - 1);
        $unconverted = [];
        $conv = function (string $amount, string $cur) use ($reporting, &$unconverted): ?string {
            $v = FxRates::convert($amount, $cur, $reporting);
            if ($v === null) {
                $unconverted[$cur] = true;
            }

            return $v;
        };

        $monthKey = "to_char(t.occurred_at AT TIME ZONE '{$tz}', 'YYYY-MM')";
        $ledger = fn (array $accounts, bool $creditNormal) => DB::table('ledger_entries as e')->join('ledger_transactions as t', 't.id', '=', 'e.ledger_transaction_id')
            ->join('ledger_accounts as a', 'a.id', '=', 'e.ledger_account_id')->whereIn('a.code', $accounts)->where('t.occurred_at', '>=', $from->utc())
            ->selectRaw("{$monthKey} as month, e.currency, sum(".($creditNormal ? 'e.credit - e.debit' : 'e.debit - e.credit').')::text as amount')
            ->groupByRaw("{$monthKey}, e.currency")->get();

        $series = [];
        for ($m = $from; $m->lessThanOrEqualTo($now->setTimezone($tz)); $m = $m->addMonthNoOverflow()) {
            $series[$m->format('Y-m')] = ['month' => $m->format('Y-m'), 'label' => $m->format('M Y'), 'revenue' => [], 'tax' => [], 'invoiced' => [], 'collected' => [], 'revenue_reporting' => '0', 'invoiced_reporting' => '0', 'collected_reporting' => '0'];
        }
        foreach ($ledger(['4000', '4100', '4200', '4300', '4900'], true) as $r) {
            if (isset($series[$r->month])) {
                $series[$r->month]['revenue'][$r->currency] = $r->amount;
                $c = $conv($r->amount, $r->currency);
                $series[$r->month]['revenue_reporting'] = (string) BigDecimal::of($series[$r->month]['revenue_reporting'])->plus($c ?? '0');
            }
        }
        foreach ($ledger(['2200'], true) as $r) {
            if (isset($series[$r->month])) {
                $series[$r->month]['tax'][$r->currency] = $r->amount;
            }
        }
        $invKey = "to_char(issued_at AT TIME ZONE '{$tz}', 'YYYY-MM')";
        foreach (DB::table('invoices')->whereNotIn('status', ['draft', 'void'])->where('kind', '!=', 'deposit')->where('issued_at', '>=', $from->utc())
            ->selectRaw("{$invKey} as month, currency, sum(total)::text as amount")->groupByRaw("{$invKey}, currency")->get() as $r) {
            if (isset($series[$r->month])) {
                $series[$r->month]['invoiced'][$r->currency] = $r->amount;
                $series[$r->month]['invoiced_reporting'] = (string) BigDecimal::of($series[$r->month]['invoiced_reporting'])->plus($conv($r->amount, $r->currency) ?? '0');
            }
        }
        $payKey = "to_char(verified_at AT TIME ZONE '{$tz}', 'YYYY-MM')";
        foreach (DB::table('payments')->whereIn('status', ['succeeded', 'partially_refunded', 'refunded'])->where('verified_at', '>=', $from->utc())
            ->selectRaw("{$payKey} as month, currency, sum(amount)::text as amount")->groupByRaw("{$payKey}, currency")->get() as $r) {
            if (isset($series[$r->month])) {
                $series[$r->month]['collected'][$r->currency] = $r->amount;
                $series[$r->month]['collected_reporting'] = (string) BigDecimal::of($series[$r->month]['collected_reporting'])->plus($conv($r->amount, $r->currency) ?? '0');
            }
        }

        // MRR
        $mrr = [];
        foreach (DB::table('subscriptions')->whereIn('status', ['active', 'past_due'])->get(['id', 'cycle', 'currency', 'amount', 'billing_model']) as $s) {
            if ($s->billing_model === 'hourly_arrears') {
                $lastMonth = $now->setTimezone($tz)->startOfMonth();
                $hours = (string) DB::table('usage_records')->where(['subscription_id' => $s->id, 'metric' => UsageBilling::HOURS])
                    ->where('period_start', '>=', $lastMonth->subMonthNoOverflow()->utc())->where('period_start', '<', $lastMonth->utc())->sum('quantity');
                $monthly = BigDecimal::of((string) $s->amount)->multipliedBy($hours ?: '0');
            } else {
                $monthly = BigDecimal::of((string) $s->amount)->dividedBy(SubscriptionEngine::MONTHS[$s->cycle] ?? 1, 4, RoundingMode::HalfUp);
            }
            $mrr[$s->currency] = (string) BigDecimal::of($mrr[$s->currency] ?? '0')->plus($monthly);
        }
        $mrrReporting = BigDecimal::zero();
        foreach ($mrr as $cur => $v) {
            $mrrReporting = $mrrReporting->plus($conv($v, $cur) ?? '0');
        }

        // Receivables aging by days past due
        $aging = [];
        foreach (DB::table('invoices')->whereIn('status', ['unpaid', 'partially_paid', 'overdue'])->where('kind', '!=', 'deposit')
            ->get(['currency', 'due_at', 'total', 'amount_paid', 'amount_credited']) as $i) {
            $days = $i->due_at ? (int) floor(($now->getTimestamp() - CarbonImmutable::parse((string) $i->due_at)->getTimestamp()) / 86400) : 0;
            $bucket = $days <= 0 ? 'current' : ($days <= 30 ? '1_30' : ($days <= 60 ? '31_60' : ($days <= 90 ? '61_90' : 'over_90')));
            $open = BigDecimal::of((string) $i->total)->minus((string) $i->amount_paid)->minus((string) $i->amount_credited);
            $aging[$i->currency][$bucket] = (string) BigDecimal::of($aging[$i->currency][$bucket] ?? '0')->plus($open);
        }

        $startOfMonth = $now->setTimezone($tz)->startOfMonth()->utc();
        $activeAtStart = DB::table('subscriptions')->where('created_at', '<', $startOfMonth)->where(fn ($q) => $q->whereNull('cancelled_at')->orWhere('cancelled_at', '>=', $startOfMonth))->count();
        $cancelled = DB::table('subscriptions')->where('cancelled_at', '>=', $startOfMonth)->count();
        $byAccount = DB::table('ledger_entries as e')->join('ledger_transactions as t', 't.id', '=', 'e.ledger_transaction_id')->join('ledger_accounts as a', 'a.id', '=', 'e.ledger_account_id')
            ->whereIn('a.code', ['4000', '4100', '4200', '4300', '4900'])->where('t.occurred_at', '>=', $now->setTimezone($tz)->startOfMonth()->subMonthsNoOverflow(11)->utc())
            ->groupBy('a.code', 'a.name', 'e.currency')->selectRaw('a.code, a.name, e.currency, sum(e.credit - e.debit)::text as amount')->orderBy('a.code')->get();

        return [
            'reporting_currency' => $reporting, 'timezone' => $tz,
            'mrr' => $mrr, 'mrr_reporting' => (string) $mrrReporting->toScale(2, RoundingMode::HalfUp), 'arr_reporting' => (string) $mrrReporting->multipliedBy(12)->toScale(2, RoundingMode::HalfUp),
            'active_subscriptions' => DB::table('subscriptions')->whereIn('status', ['active', 'past_due'])->count(),
            'churn' => ['active_at_month_start' => $activeAtStart, 'cancelled_this_month' => $cancelled,
                'rate_percent' => $activeAtStart > 0 ? (string) BigDecimal::of($cancelled * 100)->dividedBy($activeAtStart, 2, RoundingMode::HalfUp) : '0'],
            'months' => array_values($series),
            'aging' => $aging,
            'revenue_by_account' => $byAccount,
            'wallet_liability' => DB::table('wallets')->groupBy('currency')->selectRaw('currency, sum(balance)::text as amount')->pluck('amount', 'currency'),
            'unconverted_currencies' => array_keys($unconverted),
        ];
    }
}

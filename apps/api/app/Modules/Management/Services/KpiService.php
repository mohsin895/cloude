<?php

declare(strict_types=1);

namespace App\Modules\Management\Services;

use App\Modules\Billing\Services\FxRates;
use App\Modules\Billing\Services\RevenueAnalytics;
use App\Modules\Subscriptions\Services\SubscriptionEngine;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The management dashboard: every figure is computed from the live tables on request (cached for a minute), never stored
 * or estimated. Money stays per currency; the reporting-currency total uses staff-entered exchange rates and lists any
 * currency it could not convert. Rates are "not enough data" (null) rather than a made-up 0 or 100.
 */
final class KpiService
{
    public function __construct(private readonly RevenueAnalytics $revenue) {}

    /** @return array<string, mixed> */
    public function dashboard(int $days, ?CarbonImmutable $now = null): array
    {
        $days = max(1, min(365, $days));
        $now ??= CarbonImmutable::now();
        $key = 'nelsis:kpi:'.$days.':'.$now->format('YmdHi');

        return Cache::remember($key, 60, fn () => $this->compute($days, $now));
    }

    /** @return array<string, mixed> */
    private function compute(int $days, CarbonImmutable $now): array
    {
        $since = $now->subDays($days);
        $rev = $this->revenue->overview(6, $now);
        $months = $rev['months'];
        $thisMonth = end($months) ?: null;
        $lastMonth = count($months) > 1 ? $months[count($months) - 2] : null;

        return [
            'generated_at' => $now->toIso8601String(),
            'period_days' => $days,
            'reporting_currency' => $rev['reporting_currency'],
            'customers' => $this->customers($since),
            'subscriptions' => $this->subscriptions($since),
            'mrr' => ['by_currency' => $rev['mrr'], 'reporting' => $rev['mrr_reporting']],
            'arr' => ['reporting' => $rev['arr_reporting']],
            'revenue' => ['this_month' => $thisMonth, 'last_month' => $lastMonth, 'series' => array_map(fn ($m) => ['month' => $m['month'], 'label' => $m['label'], 'revenue' => $m['revenue_reporting'], 'collected' => $m['collected_reporting']], $months)],
            'outstanding' => $this->outstanding($rev),
            'payments' => $this->payments($since),
            'failed_orders' => $this->failedOrders($since),
            'provisioning' => $this->provisioning($since),
            'utilization' => $this->utilization(),
            'domain_renewals' => $this->domainRenewals($now),
            'support' => $this->support($since, $now),
            'churn' => $this->churn($now),
            'products' => $this->products($since),
            'marketing' => $this->marketing($since),
            'unconverted_currencies' => $rev['unconverted_currencies'],
        ];
    }

    /** @return array<string, mixed> */
    private function customers(CarbonImmutable $since): array
    {
        $total = DB::table('organizations')->where('status', '!=', 'closed')->count();
        $byStatus = DB::table('organizations')->groupBy('status')->selectRaw('status, count(*) as n')->pluck('n', 'status')->all();
        $withService = DB::table('services')->whereIn('status', ['active', 'provisioning', 'suspended'])->distinct()->count('organization_id');

        return ['total' => $total, 'by_status' => $byStatus, 'new_in_period' => DB::table('organizations')->where('created_at', '>=', $since)->count(),
            'with_live_service' => $withService, 'users' => DB::table('users')->count(), 'pending_kyc' => DB::table('organizations')->where('kyc_status', 'pending')->count()];
    }

    /** @return array<string, mixed> */
    private function subscriptions(CarbonImmutable $since): array
    {
        $by = DB::table('subscriptions')->groupBy('status')->selectRaw('status, count(*) as n')->pluck('n', 'status')->all();

        return ['active' => (int) (($by['active'] ?? 0) + ($by['past_due'] ?? 0) + ($by['trialing'] ?? 0)), 'by_status' => $by,
            'new_in_period' => DB::table('subscriptions')->where('created_at', '>=', $since)->count()];
    }

    /**
     * @param  array<string, mixed>  $rev
     * @return array<string, mixed>
     */
    private function outstanding(array $rev): array
    {
        $rows = DB::table('invoices')->whereIn('status', ['unpaid', 'partially_paid', 'overdue'])->where('kind', '!=', 'deposit')
            ->groupBy('currency')->selectRaw('currency, count(*) as n, sum(total - amount_paid - amount_credited)::text as open, sum(case when due_at < now() then 1 else 0 end) as overdue_n')->get();
        $by = [];
        $rep = BigDecimal::zero();
        $unconv = [];
        foreach ($rows as $r) {
            $by[$r->currency] = ['count' => (int) $r->n, 'open' => $r->open, 'overdue_count' => (int) $r->overdue_n];
            $c = FxRates::convert((string) $r->open, $r->currency, $rev['reporting_currency']);
            if ($c === null) {
                $unconv[] = $r->currency;
            } else {
                $rep = $rep->plus($c);
            }
        }

        return ['by_currency' => $by, 'reporting' => (string) $rep->toScale(2, RoundingMode::HalfUp), 'count' => (int) array_sum(array_column($by, 'count')),
            'overdue_count' => (int) array_sum(array_column($by, 'overdue_count')), 'aging' => $rev['aging'], 'unconverted' => $unconv];
    }

    /** @return array<string, mixed> */
    private function payments(CarbonImmutable $since): array
    {
        $by = DB::table('payments')->where('created_at', '>=', $since)->groupBy('status')->selectRaw('status, count(*) as n')->pluck('n', 'status')->all();
        $ok = (int) (($by['succeeded'] ?? 0) + ($by['partially_refunded'] ?? 0) + ($by['refunded'] ?? 0));
        $failed = (int) ($by['failed'] ?? 0);
        $decided = $ok + $failed;

        // Only payments that reached an outcome count: pending and initiated ones are neither a success nor a failure yet.
        return ['by_status' => $by, 'succeeded' => $ok, 'failed' => $failed, 'pending' => (int) (($by['pending'] ?? 0) + ($by['initiated'] ?? 0)),
            'success_rate_percent' => $decided > 0 ? (string) BigDecimal::of($ok * 100)->dividedBy($decided, 1, RoundingMode::HalfUp) : null, 'decided' => $decided];
    }

    /** @return array<string, mixed> */
    private function failedOrders(CarbonImmutable $since): array
    {
        $recent = DB::table('orders as o')->join('organizations as g', 'g.id', '=', 'o.organization_id')->where('o.status', 'failed')->orderByDesc('o.updated_at')->limit(8)
            ->get(['o.id', 'o.number', 'o.total', 'o.currency', 'o.updated_at', 'g.name as organization']);

        return ['in_period' => DB::table('orders')->where('status', 'failed')->where('updated_at', '>=', $since)->count(), 'open_now' => DB::table('orders')->where('status', 'failed')->count(),
            'placed_in_period' => DB::table('orders')->where('created_at', '>=', $since)->count(), 'recent' => $recent];
    }

    /** @return array<string, mixed> */
    private function provisioning(CarbonImmutable $since): array
    {
        $failedJobs = DB::table('provisioning_jobs')->whereIn('status', ['failed', 'dead'])->where('updated_at', '>=', $since)->count();
        $manual = DB::table('provisioning_jobs')->where('status', 'queued')->whereRaw("response->>'mode' = 'manual'")->count();
        $recent = DB::table('provisioning_jobs as j')->join('services as s', 's.id', '=', 'j.service_id')->join('organizations as o', 'o.id', '=', 's.organization_id')
            ->whereIn('j.status', ['failed', 'dead'])->orderByDesc('j.updated_at')->limit(8)->get(['j.id', 'j.action', 'j.status', 'j.error', 'j.updated_at', 's.label', 'o.name as organization']);

        return ['failures_in_period' => $failedJobs, 'dead_now' => DB::table('provisioning_jobs')->where('status', 'dead')->count(), 'awaiting_manual' => $manual,
            'total_jobs_in_period' => DB::table('provisioning_jobs')->where('created_at', '>=', $since)->count(), 'recent' => $recent];
    }

    /** @return array<string, mixed> */
    private function utilization(): array
    {
        $warn = SettingsRegistry::int('management', 'utilization_warn_percent');
        // The newest sample of each active server in the last 30 minutes (agents report every minute or so).
        $latest = DB::table('compute_usage_samples as u')->join('servers as s', 's.id', '=', 'u.server_id')
            ->where('s.status', 'active')->where('u.sampled_at', '>=', now()->subMinutes(30))
            ->whereRaw('u.sampled_at = (select max(sampled_at) from compute_usage_samples x where x.server_id = u.server_id)')
            ->get(['s.id', 's.hostname', 'u.cpu_pct', 'u.mem_used_mb', 'u.mem_total_mb']);
        $cpu = $latest->pluck('cpu_pct')->map(fn ($v) => (float) $v);
        $mem = $latest->filter(fn ($r) => (int) $r->mem_total_mb > 0)->map(fn ($r) => 100 * (int) $r->mem_used_mb / (int) $r->mem_total_mb);
        $hot = $latest->filter(fn ($r) => (float) $r->cpu_pct >= $warn || ((int) $r->mem_total_mb > 0 && 100 * (int) $r->mem_used_mb / (int) $r->mem_total_mb >= $warn))
            ->map(fn ($r) => ['id' => $r->id, 'hostname' => $r->hostname, 'cpu_percent' => round((float) $r->cpu_pct, 1), 'memory_percent' => (int) $r->mem_total_mb > 0 ? round(100 * (int) $r->mem_used_mb / (int) $r->mem_total_mb, 1) : null])->values();
        $hosting = DB::table('hosting_servers as h')->leftJoin('hosting_accounts as a', fn ($j) => $j->on('a.hosting_server_id', '=', 'h.id')->whereNotIn('a.status', ['terminated']))
            ->where('h.status', 'active')->whereNotNull('h.max_accounts')->groupBy('h.id', 'h.name', 'h.max_accounts')->selectRaw('h.id, h.name, h.max_accounts, count(a.id) as accounts')->get()
            ->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'accounts' => (int) $r->accounts, 'max_accounts' => (int) $r->max_accounts, 'percent' => (int) $r->max_accounts > 0 ? round(100 * (int) $r->accounts / (int) $r->max_accounts, 1) : null]);
        $pools = DB::table('capacity_pools')->where('total_units', '>', 0)->get(['id', 'label', 'resource', 'total_units', 'reserved_units'])
            ->map(fn ($r) => ['id' => $r->id, 'label' => $r->label, 'resource' => $r->resource, 'percent' => round(100 * (int) $r->reserved_units / (int) $r->total_units, 1)]);

        return ['warn_percent' => $warn, 'servers_reporting' => $latest->count(), 'servers_active' => DB::table('servers')->where('status', 'active')->count(),
            'avg_cpu_percent' => $cpu->isEmpty() ? null : round($cpu->avg(), 1), 'avg_memory_percent' => $mem->isEmpty() ? null : round($mem->avg(), 1), 'hot_servers' => $hot,
            'hosting_servers' => $hosting->values(), 'hosting_over_warn' => $hosting->filter(fn ($h) => $h['percent'] !== null && $h['percent'] >= $warn)->count(),
            'capacity_pools' => $pools->values(), 'pools_over_warn' => $pools->filter(fn ($p) => $p['percent'] >= $warn)->count()];
    }

    /** @return array<string, mixed> */
    private function domainRenewals(CarbonImmutable $now): array
    {
        $window = SettingsRegistry::int('management', 'renewal_window_days');
        $upcoming = DB::table('domains')->whereIn('status', ['active', 'expiring'])->whereBetween('expires_at', [$now, $now->addDays($window)]);
        $next = (clone $upcoming)->orderBy('expires_at')->limit(8)->get(['id', 'fqdn', 'expires_at', 'auto_renew', 'organization_id']);

        return ['window_days' => $window, 'upcoming' => (clone $upcoming)->count(), 'upcoming_without_auto_renew' => (clone $upcoming)->where('auto_renew', false)->count(),
            'expired' => DB::table('domains')->whereIn('status', ['expired', 'redemption'])->count(), 'total' => DB::table('domains')->count(), 'next' => $next];
    }

    /** @return array<string, mixed> */
    private function support(CarbonImmutable $since, CarbonImmutable $now): array
    {
        $opened = DB::table('tickets')->where('created_at', '>=', $since);
        $firstResp = DB::table('tickets')->where('created_at', '>=', $since)->whereNotNull('first_responded_at')->selectRaw('extract(epoch from (first_responded_at - created_at))/3600 as h')->pluck('h')->map(fn ($v) => (float) $v)->sort()->values();
        $median = $firstResp->isEmpty() ? null : round((float) $firstResp[intdiv($firstResp->count() - 1, 2)], 2);
        $breached = DB::table('tickets')->where('created_at', '>=', $since)->whereNotNull('first_response_due_at')->where(fn ($q) => $q
            ->whereRaw('first_responded_at > first_response_due_at')->orWhere(fn ($x) => $x->whereNull('first_responded_at')->where('first_response_due_at', '<', $now)))->count();
        $withSla = DB::table('tickets')->where('created_at', '>=', $since)->whereNotNull('first_response_due_at')->count();
        $csat = DB::table('ticket_surveys')->whereNotNull('submitted_at')->where('submitted_at', '>=', $since)->selectRaw('count(*) as n, avg(rating) as avg')->first();

        return ['opened' => (clone $opened)->count(), 'resolved' => DB::table('tickets')->where('resolved_at', '>=', $since)->count(),
            'backlog' => DB::table('tickets')->whereNotIn('status', ['resolved', 'closed'])->count(), 'median_first_response_hours' => $median,
            'first_response_sla_breached' => $breached, 'first_response_sla_rate_percent' => $withSla > 0 ? (string) BigDecimal::of(($withSla - $breached) * 100)->dividedBy($withSla, 1, RoundingMode::HalfUp) : null,
            'csat_average' => $csat && (int) $csat->n > 0 ? round((float) $csat->avg, 2) : null, 'csat_responses' => (int) ($csat->n ?? 0)];
    }

    /** @return array<string, mixed> */
    private function churn(CarbonImmutable $now): array
    {
        $window = SettingsRegistry::int('management', 'churn_window_days');
        $start = $now->subDays($window);
        $activeAtStart = DB::table('subscriptions')->where('created_at', '<', $start)->where(fn ($q) => $q->whereNull('cancelled_at')->orWhere('cancelled_at', '>=', $start))->count();
        $cancelled = DB::table('subscriptions')->where('cancelled_at', '>=', $start)->where('created_at', '<', $start)->count();
        $lost = DB::table('subscriptions')->where('cancelled_at', '>=', $start)->groupBy('currency')->selectRaw('currency, sum(amount)::text as amount')->pluck('amount', 'currency')->all();

        return ['window_days' => $window, 'active_at_start' => $activeAtStart, 'cancelled' => $cancelled, 'cancelled_total_in_window' => DB::table('subscriptions')->where('cancelled_at', '>=', $start)->count(),
            'rate_percent' => $activeAtStart > 0 ? (string) BigDecimal::of($cancelled * 100)->dividedBy($activeAtStart, 2, RoundingMode::HalfUp) : null, 'cancelled_amount_by_currency' => $lost,
            'note' => 'Rate = subscriptions active at the start of the window that were cancelled within it.'];
    }

    /** @return array<string, mixed> */
    private function products(CarbonImmutable $since): array
    {
        $rows = DB::table('products as p')->leftJoin('services as s', fn ($j) => $j->on('s.product_id', '=', 'p.id')->whereIn('s.status', ['active', 'suspended']))
            ->groupBy('p.id', 'p.name', 'p.kind')->selectRaw('p.id, p.name, p.kind, count(s.id) as services')->orderByDesc('services')->limit(12)->get();
        $mrr = DB::table('subscriptions as sub')->join('services as s', 's.id', '=', 'sub.service_id')->whereIn('sub.status', ['active', 'past_due'])->where('sub.billing_model', '!=', 'hourly_arrears')
            ->get(['s.product_id', 'sub.currency', 'sub.amount', 'sub.cycle']);
        $per = [];
        foreach ($mrr as $s) {
            $m = SubscriptionEngine::MONTHS[$s->cycle] ?? 1;
            $per[$s->product_id][$s->currency] = (string) BigDecimal::of($per[$s->product_id][$s->currency] ?? '0')->plus(BigDecimal::of((string) $s->amount)->dividedBy($m, 4, RoundingMode::HalfUp));
        }
        $sold = DB::table('order_items as i')->join('plans as pl', 'pl.id', '=', 'i.plan_id')->join('orders as o', 'o.id', '=', 'i.order_id')->where('o.placed_at', '>=', $since)->whereIn('o.status', ['paid', 'processing', 'provisioning', 'active'])
            ->groupBy('pl.product_id')->selectRaw('pl.product_id, sum(i.quantity) as qty')->pluck('qty', 'product_id')->all();

        return ['rows' => $rows->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'kind' => $r->kind, 'live_services' => (int) $r->services, 'mrr_by_currency' => $per[$r->id] ?? [], 'sold_in_period' => (int) ($sold[$r->id] ?? 0)])->values(),
            'note' => 'MRR excludes hourly-billed servers; their revenue appears in recognised revenue.'];
    }

    /** @return array<string, mixed> */
    private function marketing(CarbonImmutable $since): array
    {
        $leads = DB::table('leads')->where('created_at', '>=', $since)->groupBy('status')->selectRaw('status, count(*) as n')->pluck('n', 'status')->all();
        $touched = DB::table('attribution_touches')->where('occurred_at', '>=', $since)->whereNotNull('organization_id')->distinct()->count('organization_id');
        $converted = DB::table('attribution_touches as t')->where('t.occurred_at', '>=', $since)->whereNotNull('t.organization_id')
            ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('orders as o')->whereColumn('o.organization_id', 't.organization_id')->whereIn('o.status', ['paid', 'processing', 'provisioning', 'active'])->whereColumn('o.placed_at', '>=', 't.occurred_at'))
            ->distinct()->count('t.organization_id');
        $campaigns = DB::table('attribution_touches as t')->leftJoin('campaigns as c', 'c.id', '=', 't.campaign_id')->where('t.occurred_at', '>=', $since)
            ->groupBy('c.id', 'c.name', 't.utm_source')->selectRaw("coalesce(c.name, '(no campaign)') as campaign, t.utm_source as source, count(*) as touches, count(distinct t.organization_id) as organizations")->orderByDesc('touches')->limit(10)->get();
        $total = array_sum($leads);

        return ['leads' => ['total' => $total, 'by_status' => $leads, 'won' => (int) ($leads['won'] ?? 0), 'win_rate_percent' => $total > 0 ? (string) BigDecimal::of(((int) ($leads['won'] ?? 0)) * 100)->dividedBy($total, 1, RoundingMode::HalfUp) : null],
            'attributed_customers' => $touched, 'converted_customers' => $converted, 'conversion_rate_percent' => $touched > 0 ? (string) BigDecimal::of($converted * 100)->dividedBy($touched, 1, RoundingMode::HalfUp) : null,
            'newsletter_signups' => DB::table('newsletter_subscriptions')->where('created_at', '>=', $since)->count(), 'affiliate_referrals' => DB::table('referrals')->where('created_at', '>=', $since)->count(), 'campaigns' => $campaigns,
            'note' => 'A touch converts when the same organisation later placed an order that reached paid or beyond. Anonymous visits are not counted.'];
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Ai\Services\Analytics;

use Illuminate\Support\Facades\DB;

/**
 * Churn RISK INDICATORS: a transparent, additive rule score over signals that exist in the database. It is not a trained
 * model and not a probability; each point of score is traceable to a named signal, and staff see the reasons.
 */
final class ChurnScorer
{
    /** @var array<string, int> */
    public const WEIGHTS = ['subscription_past_due' => 35, 'cancellation_requested' => 30, 'overdue_invoice' => 20, 'auto_renew_off_renewing_soon' => 20, 'poor_survey' => 15, 'support_friction' => 10, 'idle_servers' => 10];

    /** @return list<array<string, mixed>> */
    public function top(int $limit = 20): array
    {
        $now = now();
        $orgs = DB::table('organizations as o')->join('subscriptions as s', 's.organization_id', '=', 'o.id')->whereIn('s.status', ['active', 'trialing', 'past_due', 'suspended'])
            ->groupBy('o.id', 'o.name')->get(['o.id', 'o.name', DB::raw('count(s.id) as subs')]);
        $sig = [];
        $add = function (iterable $ids, string $key, array $detail = []) use (&$sig): void {
            foreach ($ids as $id) {
                $sig[$id][$key] = $detail[$id] ?? true;
            }
        };
        $add(DB::table('subscriptions')->whereIn('status', ['past_due', 'suspended'])->distinct()->pluck('organization_id'), 'subscription_past_due');
        $add(DB::table('services')->whereNotNull('cancel_requested_at')->whereIn('status', ['active', 'suspended'])->distinct()->pluck('organization_id'), 'cancellation_requested');
        $add(DB::table('subscriptions')->whereNotNull('cancel_at')->whereIn('status', ['active', 'past_due'])->distinct()->pluck('organization_id'), 'cancellation_requested');
        $add(DB::table('invoices')->whereIn('status', ['unpaid', 'partially_paid', 'overdue'])->where('due_at', '<', $now->copy()->subDays(7))->distinct()->pluck('organization_id'), 'overdue_invoice');
        $add(DB::table('subscriptions')->where('status', 'active')->where('auto_renew', false)->where('current_period_end', '<=', $now->copy()->addDays(30))->distinct()->pluck('organization_id'), 'auto_renew_off_renewing_soon');
        $add(DB::table('ticket_surveys as sv')->join('tickets as t', 't.id', '=', 'sv.ticket_id')->whereNotNull('t.organization_id')->where('sv.rating', '<=', 2)
            ->where('sv.created_at', '>=', $now->copy()->subDays(90))->distinct()->pluck('t.organization_id'), 'poor_survey');
        $add(DB::table('tickets')->whereNotNull('organization_id')->where('is_spam', false)->where('created_at', '>=', $now->copy()->subDays(30))->groupBy('organization_id')->havingRaw('count(*) >= 3')->pluck('organization_id'), 'support_friction');
        $idle = DB::table('servers as sv')->join('compute_usage_samples as u', 'u.server_id', '=', 'sv.id')->where('sv.status', 'active')->where('u.sampled_at', '>=', $now->copy()->subDays(14))
            ->groupBy('sv.organization_id')->havingRaw('count(u.id) >= 100 and avg(u.cpu_pct) < 3')->pluck('sv.organization_id');
        $add($idle, 'idle_servers');

        $names = ['subscription_past_due' => 'A subscription is past due or suspended', 'cancellation_requested' => 'Cancellation requested or scheduled', 'overdue_invoice' => 'Invoice unpaid more than 7 days past due',
            'auto_renew_off_renewing_soon' => 'Auto-renew is off and a service renews within 30 days', 'poor_survey' => 'A support survey in the last 90 days rated 1 or 2', 'support_friction' => '3 or more tickets in 30 days',
            'idle_servers' => 'Active servers averaged under 3% CPU for 14 days'];
        $rows = [];
        foreach ($orgs as $o) {
            $s = $sig[$o->id] ?? [];
            if (! $s) {
                continue;
            }
            $score = min(100, array_sum(array_map(fn ($k) => self::WEIGHTS[$k], array_keys($s))));
            $rows[] = ['organization_id' => $o->id, 'organization' => $o->name, 'active_subscriptions' => (int) $o->subs, 'score' => $score, 'level' => $score >= 50 ? 'high' : ($score >= 25 ? 'medium' : 'low'),
                'signals' => array_map(fn ($k) => ['signal' => $k, 'points' => self::WEIGHTS[$k], 'why' => $names[$k]], array_keys($s))];
        }
        usort($rows, fn ($a, $b) => $b['score'] <=> $a['score']);

        return array_slice($rows, 0, $limit);
    }
}

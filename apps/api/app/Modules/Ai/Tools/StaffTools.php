<?php

declare(strict_types=1);

namespace App\Modules\Ai\Tools;

use App\Modules\Ai\Services\Analytics\ChurnScorer;
use App\Modules\Ai\Services\Redactor;
use App\Modules\Billing\Services\RevenueAnalytics;
use Illuminate\Support\Facades\DB;

/** Business tools for staff. Each one needs the staff permission that already guards the same data in the admin console. */
final class StaffTools
{
    /** @return list<AiTool> */
    public static function all(): array
    {
        $none = ['type' => 'object', 'properties' => new \stdClass];

        return [
            new AiTool('sales_insights', 'Revenue, MRR/ARR, churn rate, receivables ageing and top accounts from the finance ledger (reporting currency).', ['admin'],
                ['type' => 'object', 'properties' => ['months' => ['type' => 'integer', 'description' => '1-24']]], ['months' => ['sometimes', 'integer', 'min:1', 'max:24']],
                function (array $a): array {
                    $o = app(RevenueAnalytics::class)->overview((int) ($a['months'] ?? 6));

                    return ['reporting_currency' => $o['reporting_currency'], 'mrr' => $o['mrr_reporting'], 'arr' => $o['arr_reporting'], 'active_subscriptions' => $o['active_subscriptions'], 'churn' => $o['churn'],
                        'months' => array_map(fn ($m) => ['month' => $m['month'], 'revenue' => $m['revenue_reporting']], $o['months']), 'ageing' => $o['aging'], 'top_accounts' => array_slice((array) $o['revenue_by_account'], 0, 8), 'unconverted_currencies' => $o['unconverted_currencies']];
                }, 'analytics.view'),

            new AiTool('churn_risk', 'Organisations ranked by transparent churn-risk indicators (past-due, cancellation requests, overdue invoices, poor survey ratings, ticket friction, idle servers), each with the signals that produced the score.', ['admin'],
                ['type' => 'object', 'properties' => ['limit' => ['type' => 'integer']]], ['limit' => ['sometimes', 'integer', 'min:1', 'max:30']],
                fn (array $a) => ['method' => 'Additive rule score from the listed signals; an indicator, not a probability.', 'weights' => ChurnScorer::WEIGHTS, 'organisations' => app(ChurnScorer::class)->top((int) ($a['limit'] ?? 10))], 'customers.view'),

            new AiTool('ticket_queue_stats', 'Open support tickets by status, priority and department, SLA breaches and the oldest waiting tickets.', ['admin'], $none, [],
                function (): array {
                    $open = ['open', 'awaiting_staff', 'awaiting_customer', 'on_hold'];
                    $base = fn () => DB::table('tickets')->where('is_spam', false)->whereIn('status', $open);

                    return ['by_status' => $base()->groupBy('status')->selectRaw('status, count(*) as n')->pluck('n', 'status'), 'by_priority' => $base()->groupBy('priority')->selectRaw('priority, count(*) as n')->pluck('n', 'priority'),
                        'breached_first_response' => $base()->whereNotNull('first_response_breached_at')->count(), 'breached_resolution' => $base()->whereNotNull('resolution_breached_at')->count(), 'escalated' => $base()->where('escalation_level', '>', 0)->count(),
                        'unassigned' => $base()->whereNull('assigned_to')->count(),
                        'oldest_waiting_for_staff' => DB::table('tickets')->where('status', 'awaiting_staff')->where('is_spam', false)->orderBy('created_at')->limit(5)->get(['number', 'subject', 'priority', 'created_at'])->map(fn ($t) => (array) $t)->all()];
                }, 'support.view'),

            new AiTool('get_ticket', 'Read one ticket: subject, status and the customer-visible conversation (internal staff notes are never included).', ['admin'],
                ['type' => 'object', 'properties' => ['ticket_id' => ['type' => 'string']], 'required' => ['ticket_id']], ['ticket_id' => ['required', 'regex:/^[0-9a-z]{26}$/']],
                function (array $a): array {
                    $t = DB::table('tickets as t')->join('support_departments as d', 'd.id', '=', 't.department_id')->where('t.id', $a['ticket_id'])->first(['t.id', 't.number', 't.subject', 't.status', 't.priority', 'd.name as department', 't.created_at']);
                    abort_if($t === null, 404);
                    $m = DB::table('ticket_messages')->where('ticket_id', $t->id)->where('internal', false)->orderBy('created_at')->limit(12)->get(['author_type', 'body', 'created_at']);

                    return ['ticket' => (array) $t, 'messages' => $m->map(fn ($x) => ['from' => $x->author_type === 'staff' ? 'staff' : 'customer', 'at' => $x->created_at, 'body' => mb_substr($x->body, 0, 1500)])->all()];
                }, 'support.view'),

            new AiTool('propose_ticket_triage', 'Propose changing a ticket\'s priority and/or department. It is only a proposal: a staff member with approval rights must approve it.', ['admin'],
                ['type' => 'object', 'properties' => ['ticket_id' => ['type' => 'string'], 'priority' => ['type' => 'string', 'enum' => ['low', 'normal', 'high', 'urgent']], 'department_id' => ['type' => 'string'], 'reason' => ['type' => 'string']], 'required' => ['ticket_id', 'reason']],
                ['ticket_id' => ['required', 'regex:/^[0-9a-z]{26}$/'], 'priority' => ['sometimes', 'nullable', 'in:low,normal,high,urgent'], 'department_id' => ['sometimes', 'nullable', 'regex:/^[0-9a-z]{26}$/'], 'reason' => ['required', 'string', 'max:300']],
                function (array $a): array {
                    $t = DB::table('tickets')->where('id', $a['ticket_id'])->first(['number', 'priority', 'department_id']) ?? abort(404);
                    abort_if(empty($a['priority']) && empty($a['department_id']), 422, 'Propose a priority or a department.');
                    if (! empty($a['department_id'])) {
                        abort_unless(DB::table('support_departments')->where('id', $a['department_id'])->where('active', true)->exists(), 422, 'Unknown department.');
                    }

                    return ['summary' => "Triage ticket {$t->number}: ".(! empty($a['priority']) ? "priority {$t->priority} → {$a['priority']}" : '').(! empty($a['department_id']) ? ' move department' : '').' ('.$a['reason'].')', 'params' => $a];
                }, 'support.reply', 'proposal', 'ticket.triage'),

            new AiTool('infra_alerts', 'Recent failures and alerts: failed or dead compute operations, server error events, open status incidents.', ['admin', 'infra'],
                ['type' => 'object', 'properties' => ['hours' => ['type' => 'integer']]], ['hours' => ['sometimes', 'integer', 'min:1', 'max:168']],
                function (array $a): array {
                    $since = now()->subHours((int) ($a['hours'] ?? 24));

                    return ['since' => $since->toIso8601String(),
                        'operations' => DB::table('compute_operations')->where('updated_at', '>=', $since)->whereIn('status', ['failed', 'dead'])->groupBy('action', 'status')->selectRaw('action, status, count(*) as n')->get()->map(fn ($r) => (array) $r)->all(),
                        'server_events' => DB::table('server_events')->where('created_at', '>=', $since)->whereIn('type', ['operation_failed', 'missing_at_provider', 'provider_suspended_unexpectedly'])->groupBy('type')->selectRaw('type, count(*) as n')->pluck('n', 'type'),
                        'servers_not_active' => DB::table('servers')->whereNotIn('status', ['active', 'terminated'])->groupBy('status')->selectRaw('status, count(*) as n')->pluck('n', 'status'),
                        'open_incidents' => DB::table('status_incidents')->whereNull('resolved_at')->limit(10)->get(['title', 'status', 'impact', 'created_at'])->map(fn ($r) => (array) $r)->all()];
                }, 'services.view'),

            new AiTool('security_summary', 'Security activity: security events by type and severity, failed sign-ins and blocked IPs, open abuse reports. IP addresses are partly masked.', ['admin'],
                ['type' => 'object', 'properties' => ['hours' => ['type' => 'integer']]], ['hours' => ['sometimes', 'integer', 'min:1', 'max:168']],
                function (array $a): array {
                    $since = now()->subHours((int) ($a['hours'] ?? 24));
                    $mask = fn (?string $ip) => $ip ? (str_contains($ip, ':') ? preg_replace('/:[^:]*:[^:]*$/', ':x:x', $ip) : preg_replace('/\.\d+\.\d+$/', '.x.x', $ip)) : null;
                    $fails = DB::table('login_attempts')->where('attempted_at', '>=', $since)->where('succeeded', false)->groupBy('ip', 'guard')->havingRaw('count(*) >= 5')->selectRaw('ip::text as ip, guard, count(*) as n')->orderByDesc('n')->limit(8)->get();

                    return ['since' => $since->toIso8601String(), 'events' => DB::table('security_events')->where('created_at', '>=', $since)->groupBy('type', 'severity')->selectRaw('type, severity, count(*) as n')->orderByDesc('n')->limit(20)->get()->map(fn ($r) => (array) $r)->all(),
                        'failed_sign_ins_total' => DB::table('login_attempts')->where('attempted_at', '>=', $since)->where('succeeded', false)->count(),
                        'ips_with_5_or_more_failures' => $fails->map(fn ($r) => ['ip' => $mask($r->ip), 'guard' => $r->guard, 'failures' => $r->n])->all(), 'active_ip_blocks' => DB::table('ip_blocks')->count(),
                        'open_abuse_reports' => DB::table('abuse_reports')->whereNull('resolved_at')->groupBy('category')->selectRaw('category, count(*) as n')->pluck('n', 'category')];
                }, 'security.view'),

            new AiTool('cost_analysis', 'Spend and efficiency: the AI assistant\'s own metered cost by feature and model, revenue per allocated vCPU/RAM/disk by product, and idle capacity. The system stores no supplier or datacentre costs, so no margin can be computed from it.', ['admin'],
                ['type' => 'object', 'properties' => ['days' => ['type' => 'integer']]], ['days' => ['sometimes', 'integer', 'min:1', 'max:90']],
                function (array $a): array {
                    $since = now()->subDays((int) ($a['days'] ?? 30));
                    $alloc = DB::table('servers as s')->join('subscriptions as sub', 'sub.service_id', '=', 's.service_id')->where('s.status', 'active')->whereIn('sub.status', ['active', 'past_due'])
                        ->selectRaw('s.kind, sub.currency, count(*) as servers, sum(s.vcpu) as vcpu, sum(s.ram_mb)/1024.0 as ram_gb, sum(s.disk_gb) as disk_gb, sum(sub.amount) filter (where sub.cycle = \'monthly\') as monthly_billed')
                        ->groupBy('s.kind', 'sub.currency')->get();

                    return ['ai_spend' => DB::table('ai_usage')->where('occurred_at', '>=', $since)->where('status', 'ok')->groupBy('feature', 'model_name', 'currency')
                        ->selectRaw('feature, model_name, currency, count(*) as calls, sum(tokens_in) as tokens_in, sum(tokens_out) as tokens_out, sum(cost)::text as cost')->orderByRaw('sum(cost) desc')->limit(20)->get()->map(fn ($r) => (array) $r)->all(),
                        'allocated_resources_and_monthly_billing' => $alloc->map(fn ($r) => ['kind' => $r->kind, 'currency' => $r->currency, 'servers' => (int) $r->servers, 'vcpu' => (int) $r->vcpu, 'ram_gb' => round((float) $r->ram_gb, 1), 'disk_gb' => (int) $r->disk_gb,
                            'monthly_billed_subscriptions_total' => $r->monthly_billed])->all(), 'limits' => 'Only monthly-cycle subscriptions are summed; no supplier costs exist in the system.'];
                }, 'analytics.view'),
        ];
    }

    public static function redactor(): Redactor
    {
        return app(Redactor::class);
    }
}

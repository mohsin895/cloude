<?php

declare(strict_types=1);

namespace App\Modules\Management\Services\Reports;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The reports the console can show and export. Each is a read-only query over live tables; the console lists them from here,
 * so what a report contains is always what the database holds. `date` is the column the from/to filter applies to, `status`
 * the column the status filter applies to, `permission` who may see it. Exports are CSV and are logged.
 */
final class ReportCatalog
{
    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        $cycleMonths = "case sub.cycle when 'monthly' then 1 when 'quarterly' then 3 when 'semiannual' then 6 when 'annual' then 12 when 'biennial' then 24 when 'triennial' then 36 else null end";

        return [
            'customers' => ['label' => 'Customers', 'group' => 'Customers', 'description' => 'Every organisation with its status, KYC state, live services and open balance.', 'permission' => 'customers.view', 'date' => 'o.created_at', 'status' => 'o.status', 'currency' => null,
                'search' => ['o.name', 'o.billing_email', 'o.slug'], 'order' => 'o.created_at desc',
                'columns' => [['key' => 'name', 'label' => 'Organisation'], ['key' => 'status', 'label' => 'Status'], ['key' => 'kyc_status', 'label' => 'KYC'], ['key' => 'country', 'label' => 'Country'], ['key' => 'active_services', 'label' => 'Live services', 'type' => 'int'], ['key' => 'created_at', 'label' => 'Joined', 'type' => 'datetime']],
                'query' => fn (): Builder => DB::table('organizations as o')->selectRaw("o.id, o.name, o.status, o.kyc_status, o.country_code as country, (select count(*) from services s where s.organization_id = o.id and s.status in ('active','suspended')) as active_services, o.created_at")],
            'subscriptions' => ['label' => 'Subscriptions', 'group' => 'Billing', 'description' => 'Recurring services with price, cycle and renewal date.', 'permission' => 'billing.view', 'date' => 'sub.created_at', 'status' => 'sub.status', 'currency' => 'sub.currency',
                'search' => ['o.name', 's.label'], 'order' => 'sub.next_due_at asc nulls last',
                'columns' => [['key' => 'organization', 'label' => 'Organisation'], ['key' => 'service', 'label' => 'Service'], ['key' => 'plan', 'label' => 'Plan'], ['key' => 'status', 'label' => 'Status'], ['key' => 'cycle', 'label' => 'Cycle'], ['key' => 'currency', 'label' => 'Cur.'], ['key' => 'amount', 'label' => 'Amount', 'type' => 'money'], ['key' => 'monthly_equivalent', 'label' => 'Monthly equiv.', 'type' => 'money'], ['key' => 'next_due_at', 'label' => 'Next due', 'type' => 'datetime']],
                'query' => fn (): Builder => DB::table('subscriptions as sub')->join('services as s', 's.id', '=', 'sub.service_id')->join('organizations as o', 'o.id', '=', 'sub.organization_id')->leftJoin('plans as pl', 'pl.id', '=', 's.plan_id')
                    ->selectRaw("sub.id, o.name as organization, s.label as service, pl.name as plan, sub.status, sub.cycle, sub.currency, sub.amount, round(sub.amount / nullif({$cycleMonths}, 0), 4) as monthly_equivalent, sub.next_due_at")],
            'invoices' => ['label' => 'Invoices', 'group' => 'Billing', 'description' => 'Issued invoices with paid, credited and open amounts.', 'permission' => 'billing.view', 'date' => 'i.issued_at', 'status' => 'i.status', 'currency' => 'i.currency',
                'search' => ['i.number', 'o.name'], 'order' => 'i.issued_at desc',
                'columns' => [['key' => 'number', 'label' => 'Invoice'], ['key' => 'organization', 'label' => 'Organisation'], ['key' => 'status', 'label' => 'Status'], ['key' => 'currency', 'label' => 'Cur.'], ['key' => 'total', 'label' => 'Total', 'type' => 'money'], ['key' => 'paid', 'label' => 'Paid', 'type' => 'money'], ['key' => 'credited', 'label' => 'Credited', 'type' => 'money'], ['key' => 'open', 'label' => 'Open', 'type' => 'money'], ['key' => 'issued_at', 'label' => 'Issued', 'type' => 'datetime'], ['key' => 'due_at', 'label' => 'Due', 'type' => 'datetime']],
                'query' => fn (): Builder => DB::table('invoices as i')->join('organizations as o', 'o.id', '=', 'i.organization_id')->whereNotIn('i.status', ['draft'])
                    ->selectRaw('i.id, i.number, o.name as organization, i.status, i.currency, i.total, i.amount_paid as paid, i.amount_credited as credited, (i.total - i.amount_paid - i.amount_credited) as open, i.issued_at, i.due_at')],
            'outstanding-invoices' => ['label' => 'Outstanding invoices', 'group' => 'Billing', 'description' => 'Unpaid, partly paid and overdue invoices, oldest first, with days past due.', 'permission' => 'billing.view', 'date' => 'i.issued_at', 'status' => 'i.status', 'currency' => 'i.currency',
                'search' => ['i.number', 'o.name'], 'order' => 'i.due_at asc nulls last',
                'columns' => [['key' => 'number', 'label' => 'Invoice'], ['key' => 'organization', 'label' => 'Organisation'], ['key' => 'status', 'label' => 'Status'], ['key' => 'currency', 'label' => 'Cur.'], ['key' => 'open', 'label' => 'Open', 'type' => 'money'], ['key' => 'due_at', 'label' => 'Due', 'type' => 'datetime'], ['key' => 'days_past_due', 'label' => 'Days past due', 'type' => 'int']],
                'query' => fn (): Builder => DB::table('invoices as i')->join('organizations as o', 'o.id', '=', 'i.organization_id')->whereIn('i.status', ['unpaid', 'partially_paid', 'overdue'])->where('i.kind', '!=', 'deposit')
                    ->selectRaw('i.id, i.number, o.name as organization, i.status, i.currency, (i.total - i.amount_paid - i.amount_credited) as open, i.due_at, greatest(0, floor(extract(epoch from (now() - i.due_at)) / 86400))::int as days_past_due')],
            'payments' => ['label' => 'Payments', 'group' => 'Billing', 'description' => 'Every payment attempt and its outcome.', 'permission' => 'payments.view', 'date' => 'p.created_at', 'status' => 'p.status', 'currency' => 'p.currency',
                'search' => ['o.name', 'p.reference', 'p.gateway_txn_id'], 'order' => 'p.created_at desc',
                'columns' => [['key' => 'created_at', 'label' => 'When', 'type' => 'datetime'], ['key' => 'organization', 'label' => 'Organisation'], ['key' => 'gateway', 'label' => 'Gateway'], ['key' => 'method', 'label' => 'Method'], ['key' => 'status', 'label' => 'Status'], ['key' => 'currency', 'label' => 'Cur.'], ['key' => 'amount', 'label' => 'Amount', 'type' => 'money'], ['key' => 'fee', 'label' => 'Fee', 'type' => 'money'], ['key' => 'failure_reason', 'label' => 'Failure']],
                'query' => fn (): Builder => DB::table('payments as p')->join('organizations as o', 'o.id', '=', 'p.organization_id')->leftJoin('payment_gateways as g', 'g.id', '=', 'p.payment_gateway_id')
                    ->selectRaw('p.id, p.created_at, o.name as organization, g.name as gateway, p.method, p.status, p.currency, p.amount, p.fee, p.failure_reason')],
            'refunds' => ['label' => 'Refunds', 'group' => 'Billing', 'description' => 'Refund requests and their decisions.', 'permission' => 'payments.view', 'date' => 'r.created_at', 'status' => 'r.status', 'currency' => 'r.currency',
                'search' => ['o.name', 'r.reason'], 'order' => 'r.created_at desc',
                'columns' => [['key' => 'created_at', 'label' => 'Requested', 'type' => 'datetime'], ['key' => 'organization', 'label' => 'Organisation'], ['key' => 'status', 'label' => 'Status'], ['key' => 'destination', 'label' => 'To'], ['key' => 'currency', 'label' => 'Cur.'], ['key' => 'amount', 'label' => 'Amount', 'type' => 'money'], ['key' => 'reason', 'label' => 'Reason']],
                'query' => fn (): Builder => DB::table('refunds as r')->join('payments as p', 'p.id', '=', 'r.payment_id')->join('organizations as o', 'o.id', '=', 'p.organization_id')
                    ->selectRaw('r.id, r.created_at, o.name as organization, r.status, r.destination, r.currency, r.amount, r.reason')],
            'orders' => ['label' => 'Orders', 'group' => 'Sales', 'description' => 'Placed orders with status and payment method.', 'permission' => 'orders.view', 'date' => 'ord.created_at', 'status' => 'ord.status', 'currency' => 'ord.currency',
                'search' => ['ord.number', 'o.name'], 'order' => 'ord.created_at desc',
                'columns' => [['key' => 'number', 'label' => 'Order'], ['key' => 'organization', 'label' => 'Organisation'], ['key' => 'status', 'label' => 'Status'], ['key' => 'payment_method', 'label' => 'Payment'], ['key' => 'currency', 'label' => 'Cur.'], ['key' => 'total', 'label' => 'Total', 'type' => 'money'], ['key' => 'created_at', 'label' => 'Created', 'type' => 'datetime']],
                'query' => fn (): Builder => DB::table('orders as ord')->join('organizations as o', 'o.id', '=', 'ord.organization_id')->selectRaw('ord.id, ord.number, o.name as organization, ord.status, ord.payment_method, ord.currency, ord.total, ord.created_at')],
            'provisioning-failures' => ['label' => 'Provisioning failures', 'group' => 'Operations', 'description' => 'Failed and dead provisioning jobs with the error.', 'permission' => 'services.view', 'date' => 'j.updated_at', 'status' => 'j.status', 'currency' => null,
                'search' => ['o.name', 's.label', 'j.error'], 'order' => 'j.updated_at desc', 'base_where' => ['j.status' => ['failed', 'dead']],
                'columns' => [['key' => 'updated_at', 'label' => 'When', 'type' => 'datetime'], ['key' => 'organization', 'label' => 'Organisation'], ['key' => 'service', 'label' => 'Service'], ['key' => 'action', 'label' => 'Action'], ['key' => 'status', 'label' => 'Status'], ['key' => 'attempts', 'label' => 'Attempts', 'type' => 'int'], ['key' => 'error', 'label' => 'Error']],
                'query' => fn (): Builder => DB::table('provisioning_jobs as j')->join('services as s', 's.id', '=', 'j.service_id')->join('organizations as o', 'o.id', '=', 's.organization_id')->whereIn('j.status', ['failed', 'dead'])
                    ->selectRaw('j.id, j.updated_at, o.name as organization, s.label as service, j.action, j.status, j.attempts, left(j.error, 300) as error')],
            'domain-renewals' => ['label' => 'Domain renewals', 'group' => 'Operations', 'description' => 'Domains by expiry date, with auto-renew state.', 'permission' => 'services.view', 'date' => 'd.expires_at', 'status' => 'd.status', 'currency' => null,
                'search' => ['d.fqdn', 'o.name'], 'order' => 'd.expires_at asc nulls last',
                'columns' => [['key' => 'fqdn', 'label' => 'Domain'], ['key' => 'organization', 'label' => 'Organisation'], ['key' => 'status', 'label' => 'Status'], ['key' => 'expires_at', 'label' => 'Expires', 'type' => 'datetime'], ['key' => 'days_left', 'label' => 'Days left', 'type' => 'int'], ['key' => 'auto_renew', 'label' => 'Auto-renew', 'type' => 'bool']],
                'query' => fn (): Builder => DB::table('domains as d')->join('organizations as o', 'o.id', '=', 'd.organization_id')->selectRaw('d.id, d.fqdn::text as fqdn, o.name as organization, d.status, d.expires_at, floor(extract(epoch from (d.expires_at - now())) / 86400)::int as days_left, d.auto_renew')],
            'tickets' => ['label' => 'Support tickets', 'group' => 'Support', 'description' => 'Tickets with first-response time and resolution.', 'permission' => 'support.view', 'date' => 't.created_at', 'status' => 't.status', 'currency' => null,
                'search' => ['t.number', 't.subject', 'o.name'], 'order' => 't.created_at desc',
                'columns' => [['key' => 'number', 'label' => 'Ticket'], ['key' => 'subject', 'label' => 'Subject'], ['key' => 'organization', 'label' => 'Organisation'], ['key' => 'priority', 'label' => 'Priority'], ['key' => 'status', 'label' => 'Status'], ['key' => 'first_response_hours', 'label' => 'First response (h)', 'type' => 'number'], ['key' => 'created_at', 'label' => 'Opened', 'type' => 'datetime'], ['key' => 'resolved_at', 'label' => 'Resolved', 'type' => 'datetime']],
                'query' => fn (): Builder => DB::table('tickets as t')->leftJoin('organizations as o', 'o.id', '=', 't.organization_id')
                    ->selectRaw('t.id, t.number, t.subject, o.name as organization, t.priority, t.status, round((extract(epoch from (t.first_responded_at - t.created_at)) / 3600)::numeric, 2) as first_response_hours, t.created_at, t.resolved_at')],
            'product-performance' => ['label' => 'Product performance', 'group' => 'Sales', 'description' => 'Live services and monthly recurring revenue per product and currency (hourly-billed servers excluded from MRR).', 'permission' => 'analytics.view', 'date' => null, 'status' => null, 'currency' => 'sub.currency',
                'search' => ['p.name'], 'order' => 'live_services desc',
                'columns' => [['key' => 'product', 'label' => 'Product'], ['key' => 'kind', 'label' => 'Kind'], ['key' => 'currency', 'label' => 'Cur.'], ['key' => 'live_services', 'label' => 'Live services', 'type' => 'int'], ['key' => 'mrr', 'label' => 'MRR', 'type' => 'money']],
                'query' => fn (): Builder => DB::table('products as p')->join('services as s', 's.product_id', '=', 'p.id')->join('subscriptions as sub', fn ($j) => $j->on('sub.service_id', '=', 's.id')->whereIn('sub.status', ['active', 'past_due']))
                    ->where('sub.billing_model', '!=', 'hourly_arrears')->groupBy('p.id', 'p.name', 'p.kind', 'sub.currency')
                    ->selectRaw("p.id, p.name as product, p.kind, sub.currency, count(*) as live_services, round(sum(sub.amount / nullif({$cycleMonths}, 0)), 2) as mrr")],
            'wallet-balances' => ['label' => 'Wallet balances', 'group' => 'Billing', 'description' => 'Account credit held per organisation (a liability).', 'permission' => 'billing.view', 'date' => null, 'status' => 'w.status', 'currency' => 'w.currency',
                'search' => ['o.name'], 'order' => 'w.balance desc',
                'columns' => [['key' => 'organization', 'label' => 'Organisation'], ['key' => 'currency', 'label' => 'Cur.'], ['key' => 'balance', 'label' => 'Balance', 'type' => 'money'], ['key' => 'status', 'label' => 'Status']],
                'query' => fn (): Builder => DB::table('wallets as w')->join('organizations as o', 'o.id', '=', 'w.organization_id')->selectRaw('w.id, o.name as organization, w.currency, w.balance, w.status')],
            'affiliate-commissions' => ['label' => 'Affiliate commissions', 'group' => 'Marketing', 'description' => 'Commissions earned, by status.', 'permission' => 'affiliates.manage', 'date' => 'c.created_at', 'status' => 'c.status', 'currency' => 'c.currency',
                'search' => ['a.code'], 'order' => 'c.created_at desc',
                'columns' => [['key' => 'created_at', 'label' => 'Created', 'type' => 'datetime'], ['key' => 'affiliate', 'label' => 'Affiliate code'], ['key' => 'status', 'label' => 'Status'], ['key' => 'currency', 'label' => 'Cur.'], ['key' => 'amount', 'label' => 'Amount', 'type' => 'money']],
                'query' => fn (): Builder => DB::table('commissions as c')->join('affiliates as a', 'a.id', '=', 'c.affiliate_id')->selectRaw('c.id, c.created_at, a.code as affiliate, c.status, c.currency, c.amount')],
            'leads' => ['label' => 'Leads', 'group' => 'Marketing', 'description' => 'Enquiries from the website and their pipeline status.', 'permission' => 'marketing.manage', 'date' => 'l.created_at', 'status' => 'l.status', 'currency' => null,
                'search' => ['l.name', 'l.email::text', 'l.company'], 'order' => 'l.created_at desc',
                'columns' => [['key' => 'created_at', 'label' => 'Received', 'type' => 'datetime'], ['key' => 'reference', 'label' => 'Reference'], ['key' => 'name', 'label' => 'Name'], ['key' => 'company', 'label' => 'Company'], ['key' => 'topic', 'label' => 'Topic'], ['key' => 'status', 'label' => 'Status']],
                'query' => fn (): Builder => DB::table('leads as l')->selectRaw('l.id, l.created_at, l.reference, l.name, l.company, l.topic, l.status')],
            'server-utilization' => ['label' => 'Server utilization', 'group' => 'Operations', 'description' => 'Latest CPU and memory sample of each active server (samples older than 30 minutes are not shown).', 'permission' => 'services.view', 'date' => null, 'status' => null, 'currency' => null,
                'search' => ['sv.hostname', 'o.name'], 'order' => 'u.cpu_pct desc nulls last',
                'columns' => [['key' => 'hostname', 'label' => 'Server'], ['key' => 'organization', 'label' => 'Organisation'], ['key' => 'kind', 'label' => 'Kind'], ['key' => 'cpu_percent', 'label' => 'CPU %', 'type' => 'number'], ['key' => 'memory_percent', 'label' => 'Memory %', 'type' => 'number'], ['key' => 'sampled_at', 'label' => 'Sampled', 'type' => 'datetime']],
                'query' => fn (): Builder => DB::table('servers as sv')->join('organizations as o', 'o.id', '=', 'sv.organization_id')->join('compute_usage_samples as u', fn ($j) => $j->on('u.server_id', '=', 'sv.id')->whereRaw('u.sampled_at = (select max(x.sampled_at) from compute_usage_samples x where x.server_id = sv.id)'))
                    ->where('sv.status', 'active')->where('u.sampled_at', '>=', now()->subMinutes(30))->selectRaw('sv.id, sv.hostname, o.name as organization, sv.kind, round(u.cpu_pct::numeric, 1) as cpu_percent, round((100.0 * u.mem_used_mb / nullif(u.mem_total_mb, 0))::numeric, 1) as memory_percent, u.sampled_at')],
            'staff-access' => ['label' => 'Staff access', 'group' => 'Security', 'description' => 'Staff accounts with roles, MFA and last sign-in.', 'permission' => 'staff.manage', 'date' => null, 'status' => 'st.status', 'currency' => null,
                'search' => ['st.name', 'st.email::text'], 'order' => 'st.name',
                'columns' => [['key' => 'name', 'label' => 'Name'], ['key' => 'email', 'label' => 'Email'], ['key' => 'status', 'label' => 'Status'], ['key' => 'roles', 'label' => 'Roles'], ['key' => 'mfa', 'label' => 'MFA', 'type' => 'bool'], ['key' => 'last_login_at', 'label' => 'Last sign-in', 'type' => 'datetime']],
                'query' => fn (): Builder => DB::table('staff_users as st')->selectRaw("st.id, st.name, st.email::text as email, st.status, (select string_agg(r.name, ', ' order by r.name) from staff_role sr join roles r on r.id = sr.role_id where sr.staff_user_id = st.id) as roles, (st.mfa_enabled_at is not null) as mfa, st.last_login_at")],
            'audit-log' => ['label' => 'Audit history', 'group' => 'Security', 'description' => 'Who changed what and when.', 'permission' => 'audit.view', 'date' => 'a.created_at', 'status' => null, 'currency' => null,
                'search' => ['a.event', 'a.auditable_type'], 'order' => 'a.created_at desc',
                'columns' => [['key' => 'created_at', 'label' => 'When', 'type' => 'datetime'], ['key' => 'event', 'label' => 'Event'], ['key' => 'actor_type', 'label' => 'Actor type'], ['key' => 'actor_id', 'label' => 'Actor'], ['key' => 'auditable_type', 'label' => 'Record type'], ['key' => 'auditable_id', 'label' => 'Record'], ['key' => 'ip', 'label' => 'IP']],
                'query' => fn (): Builder => DB::table('audit_logs as a')->selectRaw('a.id, a.created_at, a.event, a.actor_type, a.actor_id, a.auditable_type, a.auditable_id, host(a.ip) as ip')],
        ];
    }
}

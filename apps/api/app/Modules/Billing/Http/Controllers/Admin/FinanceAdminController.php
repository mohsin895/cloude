<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Controllers\Admin;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Core\Support\Money\MoneyMath;
use App\Core\Support\Time\TimePresenter;
use App\Modules\Administration\Models\Setting;
use App\Modules\Billing\Models\BillingRun;
use App\Modules\Billing\Models\LedgerTransaction;
use App\Modules\Billing\Models\MeteredPrice;
use App\Modules\Billing\Models\RecurringInvoiceTemplate;
use App\Modules\Billing\Services\AccountingExport;
use App\Modules\Billing\Services\BillingPolicy;
use App\Modules\Billing\Services\BillingRunner;
use App\Modules\Billing\Services\InvoiceNumberAllocator;
use App\Modules\Billing\Services\Reconciliation;
use App\Modules\Billing\Services\RecurringInvoices;
use App\Modules\Billing\Services\RevenueAnalytics;
use App\Modules\Billing\Services\UsageBilling;
use App\Modules\Billing\Services\WalletService;
use App\Modules\Companies\Models\Organization;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Management\Services\ApprovalWorkflow;
use App\Modules\Payments\Models\PaymentGateway;
use App\Modules\Payments\Models\ReconciliationRun;
use App\Modules\Portal\Services\ListQuery;
use App\Modules\Pricing\Models\ExchangeRate;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\SubscriptionEngine;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The finance console: subscriptions, account credit, usage and metered prices, recurring invoice
 * templates, late-payment policy, exchange rates, currencies, revenue analytics, reconciliation,
 * accounting exports and the billing run log. Every change is audited.
 */
final class FinanceAdminController
{
    public function __construct(private readonly AuditLogger $audit, private readonly TimePresenter $time) {}

    // ---- Subscriptions --------------------------------------------------------------------------

    public function subscriptions(Request $request): JsonResponse
    {
        $q = DB::table('subscriptions as sub')->join('services as s', 's.id', '=', 'sub.service_id')->join('organizations as o', 'o.id', '=', 'sub.organization_id')
            ->leftJoin('plans as pl', 'pl.id', '=', 's.plan_id')
            ->when($request->query('status'), fn ($w, $st) => $w->whereIn('sub.status', explode(',', (string) $st)))
            ->when(trim((string) $request->query('q')), fn ($w, $t) => $w->where(fn ($x) => $x->where('o.name', 'ilike', ListQuery::like($t))->orWhere('s.label', 'ilike', ListQuery::like($t))))
            ->orderBy('sub.current_period_end')->select('sub.*', 's.label', 's.status as service_status', 'o.name as organization', 'pl.name as plan');

        return ApiResponse::ok($q->paginate(ListQuery::perPage($request))->through(fn ($r) => [
            'id' => $r->id, 'organization' => $r->organization, 'organization_id' => $r->organization_id, 'service' => $r->label, 'service_status' => $r->service_status, 'plan' => $r->plan,
            'status' => $r->status, 'billing_model' => $r->billing_model, 'cycle' => $r->cycle, 'currency' => $r->currency, 'amount_minor' => ListQuery::minor($r->amount, $r->currency),
            'current_period_end' => $this->time->iso(CarbonImmutable::parse((string) $r->current_period_end)), 'auto_renew' => (bool) $r->auto_renew,
            'renewal_invoiced' => $r->renewal_invoiced_for !== null && $r->renewal_invoiced_for >= $r->current_period_end,
        ]));
    }

    public function subscription(string $subscription): JsonResponse
    {
        $sub = Subscription::query()->findOrFail($subscription);

        return ApiResponse::ok([
            'id' => $sub->id, 'organization_id' => $sub->organization_id, 'status' => $sub->status, 'billing_model' => $sub->billing_model, 'cycle' => $sub->cycle, 'currency' => $sub->currency,
            'amount_minor' => MoneyMath::toMinor($sub->amount), 'auto_renew' => $sub->auto_renew,
            'current_period_start' => $this->time->iso($sub->current_period_start), 'current_period_end' => $this->time->iso($sub->current_period_end),
            'grace_until' => $sub->grace_until ? $this->time->iso($sub->grace_until) : null, 'suspended_at' => $sub->suspended_at ? $this->time->iso($sub->suspended_at) : null,
            'schedules' => DB::table('subscription_schedules')->where('subscription_id', $sub->id)->orderByDesc('created_at')->limit(20)->get(['id', 'action', 'status', 'effective_at', 'result', 'payload']),
            'events' => DB::table('subscription_events')->where('subscription_id', $sub->id)->orderByDesc('created_at')->limit(50)->get(['type', 'payload', 'created_at']),
            'usage_this_month' => UsageBilling::currentMonth($sub->id),
            'invoices' => DB::table('invoices')->where('subscription_id', $sub->id)->orderByDesc('created_at')->limit(24)->get(['id', 'number', 'kind', 'status', 'total', 'period_start', 'issued_at']),
        ]);
    }

    public function renewNow(string $subscription, SubscriptionEngine $engine): JsonResponse
    {
        $invoice = $engine->renew($subscription, CarbonImmutable::now());

        return $invoice ? ApiResponse::ok(['invoice_id' => $invoice->id, 'number' => $invoice->number]) : throw ApiException::make('subscription.not_renewable', 'This period is already invoiced, or the subscription is set to end.', 409);
    }

    public function grace(Request $request, string $subscription): JsonResponse
    {
        $data = $request->validate(['until' => ['required', 'date', 'after:now'], 'reason' => ['required', 'string', 'min:5', 'max:500']]);
        $sub = Subscription::query()->findOrFail($subscription);
        $sub->forceFill(['grace_until' => CarbonImmutable::parse($data['until'])])->save();
        $this->audit->record('subscription.grace_extended', $sub, null, ['grace_until' => $data['until']], ['reason' => $data['reason']]);

        return $this->subscription($sub->id);
    }

    public function changePlan(Request $request, string $subscription, SubscriptionEngine $engine): JsonResponse
    {
        $data = $request->validate(['plan_id' => ['required', 'string', 'size:26'], 'when' => ['required', Rule::in(['now', 'period_end'])]]);
        $r = $engine->changePlan(Subscription::query()->findOrFail($subscription), $data['plan_id'], $data['when'], $this->staff($request));
        $this->audit->record('subscription.plan_change', $r['schedule']);

        return $this->subscription($subscription);
    }

    public function reinstate(Request $request, string $subscription, SubscriptionEngine $engine): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);
        $sub = Subscription::query()->findOrFail($subscription);
        DB::transaction(fn () => $engine->reinstate($sub));
        $this->audit->record('subscription.reinstated', $sub, null, null, ['reason' => $data['reason']]);

        return $this->subscription($sub->id);
    }

    /** Customer organisations to bill: search by name, legal name, tax id or owner email. */
    public function organizations(Request $request): JsonResponse
    {
        $t = trim((string) $request->query('q'));
        $rows = DB::table('organizations as o')->leftJoin('users as u', 'u.id', '=', 'o.owner_id')
            ->when($t !== '', fn ($q) => $q->where(fn ($w) => $w->where('o.name', 'ilike', ListQuery::like($t))->orWhere('o.legal_name', 'ilike', ListQuery::like($t))
                ->orWhere('o.tax_id', 'ilike', ListQuery::like($t))->orWhere('u.email', 'ilike', ListQuery::like($t))))
            ->orderBy('o.name')->limit(25)->get(['o.id', 'o.name', 'o.country_code', 'o.billing_email', 'u.email as owner_email']);

        return ApiResponse::ok($rows->map(fn ($o) => (array) $o)->all());
    }

    // ---- Account credit ---------------------------------------------------------------------------

    public function wallet(string $organization): JsonResponse
    {
        $org = Organization::query()->findOrFail($organization);
        $wallets = DB::table('wallets')->where('organization_id', $org->id)->get();

        return ApiResponse::ok([
            'organization' => ['id' => $org->id, 'name' => $org->name, 'auto_pay_from_wallet' => $org->auto_pay_from_wallet],
            'wallets' => $wallets->map(fn ($w) => ['id' => $w->id, 'currency' => $w->currency, 'status' => $w->status, 'balance_minor' => ListQuery::minor($w->balance, $w->currency)]),
            'transactions' => DB::table('ledger_entries as e')->join('ledger_transactions as t', 't.id', '=', 'e.ledger_transaction_id')->whereIn('e.wallet_id', $wallets->pluck('id'))
                ->orderByDesc('t.occurred_at')->limit(100)->get(['t.id', 't.type', 't.description', 't.occurred_at', 't.reverses_transaction_id', 'e.currency', 'e.debit', 'e.credit'])
                ->map(fn ($e) => ['id' => $e->id, 'type' => $e->type, 'description' => $e->description, 'at' => $this->time->iso(CarbonImmutable::parse((string) $e->occurred_at)), 'currency' => $e->currency,
                    'amount_minor' => ListQuery::minor($e->credit, $e->currency) - ListQuery::minor($e->debit, $e->currency), 'reversible' => $e->type === 'wallet.credit_granted'
                        && ! DB::table('ledger_transactions')->where('reverses_transaction_id', $e->id)->exists()]),
        ]);
    }

    public function grantCredit(Request $request, string $organization, WalletService $wallets, ApprovalWorkflow $approvals): JsonResponse
    {
        $data = $request->validate(['currency' => ['required', Rule::in((array) config('nelsis.money.enabled_currencies'))], 'amount_minor' => ['required', 'integer', 'min:1', 'max:1000000000'],
            'reason' => ['required', 'string', 'min:5', 'max:500']]);
        $key = (string) ($request->header('Idempotency-Key') ?: throw ApiException::make('idempotency.key_required', 'Send an Idempotency-Key header.', 428));
        // A credit above the approval policy's threshold is never posted directly: it is requested and a second person decides.
        if ($approvals->requires('wallet.credit', (int) $data['amount_minor'], $data['currency'])) {
            throw ApiException::make('approval.required', 'This credit needs a second person\'s approval. Request it from the approvals screen.', 409, ['action' => 'wallet.credit']);
        }
        $tx = $wallets->grantCredit(Organization::query()->findOrFail($organization), $data['currency'], (int) $data['amount_minor'], $data['reason'], $this->staff($request), $key);
        $this->audit->record('wallet.credit_granted', $tx, null, ['amount_minor' => $data['amount_minor'], 'currency' => $data['currency']], ['reason' => $data['reason']]);

        return $this->wallet($organization);
    }

    public function reverseCredit(Request $request, string $organization, string $transaction, WalletService $wallets): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);
        $tx = LedgerTransaction::query()->where(['id' => $transaction, 'organization_id' => $organization])->firstOrFail();
        $rev = $wallets->reverseCredit($tx, $data['reason']);
        $this->audit->record('wallet.credit_reversed', $rev, null, null, ['reason' => $data['reason']]);

        return $this->wallet($organization);
    }

    // ---- Usage and metered prices ---------------------------------------------------------------

    public function recordUsage(Request $request, UsageBilling $usage): JsonResponse
    {
        $data = $request->validate(['subscription_id' => ['required', 'string', 'size:26'], 'metric' => ['required', 'string', 'max:48'], 'quantity' => ['required', 'numeric', 'min:0'],
            'period_start' => ['required', 'date'], 'period_end' => ['required', 'date', 'after:period_start'], 'idempotency_key' => ['required', 'string', 'min:8', 'max:150']]);
        $r = $usage->record(Subscription::query()->findOrFail($data['subscription_id']), $data['metric'], (string) $data['quantity'], CarbonImmutable::parse($data['period_start']),
            CarbonImmutable::parse($data['period_end']), 'staff', 'staff:'.$data['idempotency_key']);

        return ApiResponse::created(['id' => $r->id, 'invoice_id' => $r->invoice_id]);
    }

    public function meteredPrices(Request $request): JsonResponse
    {
        return ApiResponse::ok(MeteredPrice::query()->when($request->query('plan_id'), fn ($q, $p) => $q->where('plan_id', $p))->orderBy('plan_id')->orderBy('metric')->get()
            ->map(fn (MeteredPrice $m) => ['id' => $m->id, 'plan_id' => $m->plan_id, 'plan' => DB::table('plans')->where('id', $m->plan_id)->value('name'), 'metric' => $m->metric, 'label' => $m->label,
                'unit' => $m->unit, 'currency' => $m->currency, 'unit_amount' => (string) $m->unit_amount->getAmount(), 'included_quantity' => rtrim(rtrim((string) $m->included_quantity, '0'), '.'),
                'effective_from' => $this->time->iso($m->effective_from), 'effective_to' => $m->effective_to ? $this->time->iso($m->effective_to) : null]),
            ['plans' => DB::table('plans as pl')->join('products as p', 'p.id', '=', 'pl.product_id')->where('pl.status', 'active')->orderBy('p.name')->orderBy('pl.sort')
                ->get(['pl.id', 'pl.name', 'p.name as product'])->map(fn ($r) => ['id' => $r->id, 'name' => "{$r->product} — {$r->name}"])->all()]);
    }

    public function storeMeteredPrice(Request $request): JsonResponse
    {
        $data = $request->validate(['plan_id' => ['required', 'string', 'size:26', Rule::exists('plans', 'id')], 'metric' => ['required', 'regex:/^[a-z][a-z0-9_]{1,47}$/', Rule::notIn([UsageBilling::HOURS])],
            'label' => ['required', 'string', 'max:120'], 'unit' => ['required', 'string', 'max:24'], 'currency' => ['required', Rule::in((array) config('nelsis.money.enabled_currencies'))],
            'unit_amount' => ['required', 'numeric', 'min:0', 'max:1000000'], 'included_quantity' => ['nullable', 'numeric', 'min:0'], 'effective_from' => ['nullable', 'date', 'after_or_equal:today']]);
        $m = DB::transaction(function () use ($data) {
            $from = isset($data['effective_from']) ? CarbonImmutable::parse($data['effective_from']) : now();
            MeteredPrice::query()->where(['plan_id' => $data['plan_id'], 'metric' => $data['metric'], 'currency' => $data['currency']])->whereNull('effective_to')->update(['effective_to' => $from, 'updated_at' => now()]);

            return MeteredPrice::query()->create(['plan_id' => $data['plan_id'], 'metric' => $data['metric'], 'label' => $data['label'], 'unit' => $data['unit'], 'currency' => $data['currency'],
                'unit_amount' => (string) $data['unit_amount'], 'included_quantity' => (string) ($data['included_quantity'] ?? 0), 'effective_from' => $from]);
        });
        $this->audit->record('metered_price.created', $m);

        return ApiResponse::created(['id' => $m->id]);
    }

    // ---- Recurring invoice templates ------------------------------------------------------------

    public function templates(): JsonResponse
    {
        return ApiResponse::ok(RecurringInvoiceTemplate::query()->orderByDesc('active')->orderBy('next_run_at')->get()->map(fn (RecurringInvoiceTemplate $t) => [
            'id' => $t->id, 'organization_id' => $t->organization_id, 'organization' => DB::table('organizations')->where('id', $t->organization_id)->value('name'), 'name' => $t->name,
            'currency' => $t->currency, 'lines' => $t->lines, 'interval' => $t->interval, 'anchor_day' => $t->anchor_day, 'timezone' => $t->timezone, 'due_days' => $t->due_days,
            'next_run_at' => $this->time->iso($t->next_run_at), 'ends_at' => $t->ends_at ? $this->time->iso($t->ends_at) : null, 'active' => $t->active,
            'invoices' => DB::table('invoices')->where('recurring_template_id', $t->id)->count(),
        ]));
    }

    public function storeTemplate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'organization_id' => ['required', 'string', 'size:26', Rule::exists('organizations', 'id')], 'name' => ['required', 'string', 'max:160'],
            'currency' => ['required', Rule::in((array) config('nelsis.money.enabled_currencies'))], 'interval' => ['required', Rule::in(array_keys(RecurringInvoices::MONTHS))],
            'anchor_day' => ['required', 'integer', 'min:1', 'max:28'], 'timezone' => ['nullable', 'timezone:all'], 'due_days' => ['nullable', 'integer', 'min:0', 'max:120'],
            'starts_on' => ['nullable', 'date'], 'ends_at' => ['nullable', 'date', 'after:today'],
            'lines' => ['required', 'array', 'min:1', 'max:30'], 'lines.*.description' => ['required', 'string', 'max:250'], 'lines.*.quantity' => ['required', 'numeric', 'gt:0'],
            'lines.*.unit_amount' => ['required', 'numeric', 'min:0'], 'lines.*.tax_class' => ['nullable', 'string', 'max:32'], 'lines.*.revenue_account' => ['nullable', Rule::in(['4000', '4100', '4200', '4300'])],
        ]);
        $tz = $data['timezone'] ?? InvoiceNumberAllocator::timezone();
        $from = isset($data['starts_on']) ? CarbonImmutable::parse($data['starts_on'], $tz)->max(now()) : now();
        $t = RecurringInvoiceTemplate::query()->create(['organization_id' => $data['organization_id'], 'name' => $data['name'], 'currency' => $data['currency'],
            'lines' => array_map(fn ($l) => ['description' => $l['description'], 'quantity' => (string) $l['quantity'], 'unit_amount' => (string) $l['unit_amount'],
                'tax_class' => $l['tax_class'] ?? 'standard', 'revenue_account' => $l['revenue_account'] ?? '4300'], $data['lines']),
            'interval' => $data['interval'], 'anchor_day' => $data['anchor_day'], 'timezone' => $tz, 'due_days' => $data['due_days'] ?? 14,
            'next_run_at' => RecurringInvoices::firstRun($from, (int) $data['anchor_day'], $tz), 'ends_at' => $data['ends_at'] ?? null, 'active' => true, 'created_by' => $this->staff($request)->id]);
        $this->audit->record('recurring_template.created', $t);

        return ApiResponse::created(['id' => $t->id, 'next_run_at' => $this->time->iso($t->next_run_at)]);
    }

    public function toggleTemplate(Request $request, string $template): JsonResponse
    {
        $data = $request->validate(['active' => ['required', 'boolean']]);
        $t = RecurringInvoiceTemplate::query()->findOrFail($template);
        $patch = ['active' => $data['active']];
        if ($data['active'] && $t->next_run_at->isPast()) {
            $patch['next_run_at'] = RecurringInvoices::firstRun(now(), $t->anchor_day, $t->timezone); // resuming never back-bills skipped periods
        }
        $t->forceFill($patch)->save();
        $this->audit->record('recurring_template.'.($data['active'] ? 'resumed' : 'paused'), $t);

        return $this->templates();
    }

    // ---- Policy, exchange rates, currencies -----------------------------------------------------

    public function policy(Request $request): JsonResponse
    {
        if ($request->isMethod('put')) {
            $rules = [];
            foreach (BillingPolicy::KEYS as $k => [$min, $max]) {
                $rules[$k] = ['sometimes', 'integer', "min:{$min}", "max:{$max}"];
            }
            foreach (BillingPolicy::LISTS as $k) {
                $rules[$k] = ['sometimes', 'array', 'max:6'];
                $rules[$k.'.*'] = ['integer', 'min:1', 'max:60'];
            }
            $data = $request->validate($rules);
            foreach ($data as $k => $v) {
                Setting::query()->updateOrCreate(['group' => 'billing', 'key' => $k], ['value' => is_array($v) ? array_values(array_unique(array_map('intval', $v))) : (int) $v, 'is_secret' => false, 'updated_by' => $this->staff($request)->id]);
            }
            BillingPolicy::forget();
            $this->audit->record('billing.policy_updated', null, null, $data);
        }

        return ApiResponse::ok(BillingPolicy::all() + ['timezone' => InvoiceNumberAllocator::timezone(), 'reporting_currency' => config('nelsis.billing.reporting_currency')]);
    }

    public function rates(): JsonResponse
    {
        return ApiResponse::ok(ExchangeRate::query()->orderByDesc('fetched_at')->limit(200)->get()->map(fn (ExchangeRate $r) => ['id' => $r->id, 'base' => $r->base_currency, 'quote' => $r->quote_currency,
            'rate' => rtrim(rtrim((string) $r->rate, '0'), '.'), 'source' => $r->source, 'effective_at' => $this->time->iso($r->fetched_at), 'note' => $r->note]));
    }

    public function storeRate(Request $request): JsonResponse
    {
        $currencies = DB::table('currencies')->pluck('code')->all();
        $data = $request->validate(['base' => ['required', Rule::in($currencies)], 'quote' => ['required', Rule::in($currencies), 'different:base'], 'rate' => ['required', 'numeric', 'gt:0', 'max:1000000'],
            'effective_at' => ['nullable', 'date', 'before_or_equal:now'], 'note' => ['nullable', 'string', 'max:300']]);
        $r = ExchangeRate::query()->create(['base_currency' => $data['base'], 'quote_currency' => $data['quote'], 'rate' => (string) $data['rate'], 'source' => 'manual',
            'fetched_at' => isset($data['effective_at']) ? CarbonImmutable::parse($data['effective_at']) : now(), 'entered_by' => $this->staff($request)->id, 'note' => $data['note'] ?? null]);
        $this->audit->record('exchange_rate.created', $r);

        return $this->rates();
    }

    public function currencies(): JsonResponse
    {
        return ApiResponse::ok(DB::table('currencies')->orderByDesc('enabled')->orderBy('code')->get(['code', 'name', 'symbol', 'minor_unit', 'enabled'])->map(fn ($c) => (array) $c + [
            'in_use' => DB::table('subscriptions')->where('currency', $c->code)->whereIn('status', ['active', 'past_due', 'suspended'])->exists()
                || DB::table('wallets')->where('currency', $c->code)->where('balance', '>', 0)->exists()
                || DB::table('invoices')->where('currency', $c->code)->whereIn('status', ['unpaid', 'partially_paid', 'overdue'])->exists(),
            'default' => $c->code === config('nelsis.money.default_currency'),
        ]));
    }

    public function updateCurrency(Request $request, string $code): JsonResponse
    {
        $data = $request->validate(['enabled' => ['required', 'boolean']]);
        $c = DB::table('currencies')->where('code', strtoupper($code))->first() ?? throw ApiException::make('currency.not_found', 'Unknown currency.', 404);
        $row = collect($this->currencies()->getData(true)['data'])->firstWhere('code', $c->code);
        if (! $data['enabled'] && ($row['default'] || $row['in_use'])) {
            throw ApiException::make('currency.in_use', $row['default'] ? 'The default currency cannot be switched off.' : 'This currency has active subscriptions, account balances or open invoices. It cannot be switched off.', 409);
        }
        DB::table('currencies')->where('code', $c->code)->update(['enabled' => $data['enabled'], 'updated_at' => now()]);
        Cache::forget('nelsis:enabled-currencies');
        $this->audit->record('currency.'.($data['enabled'] ? 'enabled' : 'disabled'), null, null, ['code' => $c->code]);

        return $this->currencies();
    }

    // ---- Analytics, reconciliation, exports, runs ------------------------------------------------

    public function analytics(Request $request, RevenueAnalytics $analytics): JsonResponse
    {
        return ApiResponse::ok($analytics->overview(max(3, min(24, (int) $request->query('months', 12)))));
    }

    public function integrity(Reconciliation $reconciliation): JsonResponse
    {
        return ApiResponse::ok($reconciliation->integrity());
    }

    public function statements(): JsonResponse
    {
        return ApiResponse::ok(ReconciliationRun::query()->orderByDesc('created_at')->limit(50)->get()->map(fn (ReconciliationRun $r) => ['id' => $r->id,
            'gateway' => DB::table('payment_gateways')->where('id', $r->payment_gateway_id)->value('name'), 'statement_date' => (string) $r->statement_date, 'status' => $r->status,
            'matched' => $r->matched_count, 'unmatched' => $r->unmatched_count, 'created_at' => $this->time->iso($r->created_at)]));
    }

    public function importStatement(Request $request, Reconciliation $reconciliation): JsonResponse
    {
        $data = $request->validate(['gateway' => ['required', 'string', Rule::exists('payment_gateways', 'code')], 'from' => ['required', 'date'], 'to' => ['required', 'date', 'after_or_equal:from'],
            'csv' => ['required', 'string', 'max:3000000']]);
        $run = $reconciliation->statement(PaymentGateway::query()->where('code', $data['gateway'])->firstOrFail(), $data['csv'], CarbonImmutable::parse($data['from']), CarbonImmutable::parse($data['to']), $this->staff($request));
        $this->audit->record('reconciliation.imported', $run);

        return $this->statement($run->id);
    }

    public function statement(string $run): JsonResponse
    {
        $r = ReconciliationRun::query()->findOrFail($run);

        return ApiResponse::ok(['id' => $r->id, 'statement_date' => (string) $r->statement_date, 'matched' => $r->matched_count, 'unmatched' => $r->unmatched_count,
            'items' => DB::table('reconciliation_items as i')->leftJoin('payments as p', 'p.id', '=', 'i.payment_id')->where('i.reconciliation_run_id', $r->id)
                ->orderByRaw("i.result = 'matched'")->orderBy('i.created_at')->limit(1000)
                ->get(['i.id', 'i.gateway_txn_id', 'i.currency', 'i.amount', 'i.result', 'i.resolved_at', 'p.reference', 'p.amount as local_amount', 'p.currency as local_currency'])]);
    }

    public function resolveItem(Request $request, string $item): JsonResponse
    {
        $request->validate(['note' => ['required', 'string', 'min:5', 'max:500']]);
        DB::table('reconciliation_items')->where('id', $item)->whereNull('resolved_at')->update(['resolved_at' => now(), 'resolved_by' => $this->staff($request)->id, 'updated_at' => now()]);
        $this->audit->record('reconciliation.item_resolved', null, null, ['item' => $item, 'note' => $request->input('note')]);

        return ApiResponse::noContent();
    }

    public function export(Request $request, string $report, AccountingExport $export): StreamedResponse
    {
        if (! in_array($report, AccountingExport::REPORTS, true)) {
            throw ApiException::make('export.unknown', 'Unknown report.', 404);
        }
        $data = $request->validate(['from' => ['required', 'date'], 'to' => ['required', 'date', 'after_or_equal:from']]);
        $from = CarbonImmutable::parse($data['from'], InvoiceNumberAllocator::timezone());
        $to = CarbonImmutable::parse($data['to'], InvoiceNumberAllocator::timezone());
        if ($from->diffInDays($to) > 400) {
            throw ApiException::make('export.range', 'Export at most 400 days at a time.', 422);
        }
        $this->audit->record('billing.exported', null, null, ['report' => $report, 'from' => $data['from'], 'to' => $data['to']]);

        return $export->stream($report, $from, $to);
    }

    public function runs(): JsonResponse
    {
        return ApiResponse::ok(BillingRun::query()->orderByDesc('started_at')->limit(60)->get()->map(fn (BillingRun $r) => ['job' => $r->job, 'period' => $r->period_key, 'status' => $r->status,
            'processed' => $r->processed, 'failures' => $r->failures, 'error' => $r->error, 'started_at' => $this->time->iso($r->started_at),
            'finished_at' => $r->finished_at ? $this->time->iso($r->finished_at) : null]));
    }

    public function runNow(BillingRunner $runner): JsonResponse
    {
        $result = $runner->run();
        $this->audit->record('billing.run_manually', null, null, ['result' => $result]);

        return ApiResponse::ok($result);
    }

    private function staff(Request $request): StaffUser
    {
        /** @var StaffUser $s */
        $s = $request->user();

        return $s;
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Portal\Http\Controllers;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Core\Support\Money\MoneyMath;
use App\Core\Support\Time\TimePresenter;
use App\Modules\Billing\Http\Controllers\PortalBillingController;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Services\InvoiceService;
use App\Modules\Billing\Services\WalletService;
use App\Modules\Companies\Services\OrganizationContext;
use App\Modules\Payments\Services\GatewayRegistry;
use App\Modules\Portal\Services\ListQuery;
use App\Modules\Portal\Services\ServiceTypes;
use App\Modules\Subscriptions\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/** Billing overview, spending analytics, invoices, payments, wallet and subscriptions. Read access needs billing.view. */
final class BillingController
{
    private const OPEN = ['unpaid', 'partially_paid', 'overdue'];

    public function __construct(private readonly TimePresenter $time) {}

    /** Outstanding balance, next invoices, wallet balances and the payment methods available online. */
    public function summary(Request $request): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('billing.view');
        $org = $ctx->organization->id;

        return ApiResponse::ok([
            'outstanding' => self::outstanding($org),
            'overdue_count' => DB::table('invoices')->where('organization_id', $org)->whereIn('status', self::OPEN)->where('due_at', '<', now())->count(),
            'upcoming' => DB::table('invoices')->where('organization_id', $org)->whereIn('status', self::OPEN)->orderBy('due_at')->limit(5)->get()
                ->map(fn ($i) => $this->invoiceRow($i)),
            'wallets' => DB::table('wallets')->where('organization_id', $org)->orderBy('currency')->get()
                ->map(fn ($w) => ['currency' => $w->currency, 'balance_minor' => ListQuery::minor($w->balance, $w->currency), 'status' => $w->status]),
            'payment_methods' => self::paymentMethods(),
            'next_renewals' => DB::table('subscriptions as sub')->join('services as s', 's.id', '=', 'sub.service_id')->join('plans as pl', 'pl.id', '=', 's.plan_id')
                ->where('sub.organization_id', $org)->whereIn('sub.status', ['active', 'past_due'])->whereNull('sub.cancel_at')
                ->orderBy('sub.next_due_at')->limit(5)
                ->get(['sub.id', 'sub.next_due_at', 'sub.amount', 'sub.currency', 'sub.cycle', 's.id as service_id', 's.label', 'pl.name as plan'])
                ->map(fn ($r) => ['subscription_id' => $r->id, 'service_id' => $r->service_id, 'name' => $r->label ?? $r->plan, 'next_due_at' => $this->iso($r->next_due_at),
                    'amount_minor' => ListQuery::minor($r->amount, $r->currency), 'currency' => $r->currency, 'cycle' => $r->cycle]),
        ]);
    }

    /** Paid invoice totals by month (by payment date) and by service type, per currency. */
    public function spending(Request $request): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('billing.view');
        $months = (int) ($request->validate(['months' => ['sometimes', 'integer', 'between:3,24']])['months'] ?? 12);
        $from = now()->startOfMonth()->subMonths($months - 1);

        $monthly = DB::table('invoices')->where('organization_id', $ctx->organization->id)->where('status', 'paid')->where('paid_at', '>=', $from)
            ->selectRaw("to_char(date_trunc('month', paid_at), 'YYYY-MM') as month, currency, sum(total) as total")
            ->groupBy('month', 'currency')->get();
        $byType = DB::table('invoice_lines as l')->join('invoices as i', 'i.id', '=', 'l.invoice_id')
            ->leftJoin('services as s', 's.id', '=', 'l.service_id')->leftJoin('products as p', 'p.id', '=', 's.product_id')
            ->where('i.organization_id', $ctx->organization->id)->where('i.status', 'paid')->where('i.paid_at', '>=', $from)
            ->selectRaw('p.slug, l.currency, sum(l.total) as total')->groupBy('p.slug', 'l.currency')->get();

        $currencies = $monthly->pluck('currency')->unique()->values();
        $series = [];
        foreach ($currencies as $cur) {
            $points = [];
            for ($m = 0; $m < $months; $m++) {
                $key = $from->addMonths($m)->format('Y-m');
                $row = $monthly->first(fn ($r) => $r->month === $key && $r->currency === $cur);
                $points[] = ['month' => $key, 'amount_minor' => $row ? ListQuery::minor($row->total, $cur) : 0];
            }
            $series[] = ['currency' => $cur, 'points' => $points];
        }
        $types = [];
        foreach ($byType as $r) {
            $t = $r->slug ? ServiceTypes::of($r->slug) : 'other';
            $types[$r->currency][$t] = ($types[$r->currency][$t] ?? MoneyMath::zero($r->currency))->plus(MoneyMath::of($r->total, $r->currency));
        }

        return ApiResponse::ok([
            'months' => $months,
            'series' => $series,
            'by_type' => collect($types)->map(fn ($byT, $cur) => ['currency' => $cur, 'types' => collect($byT)->map(fn ($m, $t) => ['type' => $t, 'amount_minor' => MoneyMath::toMinor($m)])->sortByDesc('amount_minor')->values()])->values(),
        ]);
    }

    public function invoices(Request $request): Response
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('billing.view');
        $f = $request->validate([
            'status' => ['sometimes', 'nullable', Rule::in(['unpaid', 'partially_paid', 'paid', 'overdue', 'void', 'refunded', 'open'])],
            'from' => ['sometimes', 'nullable', 'date'], 'to' => ['sometimes', 'nullable', 'date'],
            'search' => ['sometimes', 'nullable', 'string', 'max:40'],
        ]);
        $q = DB::table('invoices')->where('organization_id', $ctx->organization->id)->where('status', '!=', 'draft') // drafts are never shown to customers
            ->when($f['status'] ?? null, fn ($q, $s) => $s === 'open' ? $q->whereIn('status', self::OPEN) : $q->where('status', $s))
            ->when($f['from'] ?? null, fn ($q, $d) => $q->where('issued_at', '>=', CarbonImmutable::parse($d, app(TimePresenter::class)->timezone())->startOfDay()))
            ->when($f['to'] ?? null, fn ($q, $d) => $q->where('issued_at', '<=', CarbonImmutable::parse($d, app(TimePresenter::class)->timezone())->endOfDay()))
            ->when($f['search'] ?? null, fn ($q, $s) => $q->where('number', 'ilike', ListQuery::like($s)));
        ListQuery::sort($q, $request, ['issued_at' => 'issued_at', 'due_at' => 'due_at', 'total' => 'total', 'number' => 'number'], '-issued_at');

        if (ListQuery::wantsCsv($request)) {
            return ListQuery::csv('invoices', ['Number', 'Status', 'Issued', 'Due', 'Paid', 'Currency', 'Subtotal', 'Tax', 'Total', 'Amount paid'], (function () use ($q) {
                foreach ($q->limit(ListQuery::CSV_LIMIT)->cursor() as $i) {
                    yield [$i->number, $i->status, $this->iso($i->issued_at), $this->iso($i->due_at), $this->iso($i->paid_at), $i->currency,
                        ListQuery::decimal($i->subtotal, $i->currency), ListQuery::decimal($i->tax_total, $i->currency), ListQuery::decimal($i->total, $i->currency), ListQuery::decimal($i->amount_paid, $i->currency)];
                }
            })());
        }

        return ApiResponse::ok($q->paginate(ListQuery::perPage($request))->through(fn ($i) => $this->invoiceRow($i)));
    }

    public function invoice(Request $request, string $organization, string $invoice): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('billing.view');
        $i = preg_match('/^[0-9a-z]{26}$/', $invoice) ? DB::table('invoices')->where(['organization_id' => $ctx->organization->id, 'id' => $invoice])->where('status', '!=', 'draft')->first() : null;
        if (! $i) {
            throw ApiException::make('invoice.not_found', 'Invoice not found.', 404);
        }
        $entity = DB::table('billing_entities')->where('id', $i->billing_entity_id)->first(['legal_name', 'tax_number', 'address']);

        return ApiResponse::ok($this->invoiceRow($i) + [
            'subtotal_minor' => ListQuery::minor($i->subtotal, $i->currency),
            'tax_minor' => ListQuery::minor($i->tax_total, $i->currency),
            'billing_address' => json_decode((string) $i->billing_address, true),
            'issuer' => $entity ? ['legal_name' => $entity->legal_name, 'tax_number' => $entity->tax_number, 'address' => json_decode((string) $entity->address, true)] : null,
            'lines' => DB::table('invoice_lines')->where('invoice_id', $i->id)->orderBy('created_at')->get()->map(fn ($l) => [
                'description' => $l->description, 'service_id' => $l->service_id, 'quantity' => rtrim(rtrim((string) $l->quantity, '0'), '.'),
                'period_start' => $this->iso($l->period_start), 'period_end' => $this->iso($l->period_end),
                'unit_amount_minor' => ListQuery::minor($l->unit_amount, $l->currency), 'tax_rate_percent' => rtrim(rtrim((string) $l->tax_rate_percent, '0'), '.'),
                'tax_minor' => ListQuery::minor($l->tax_amount, $l->currency), 'total_minor' => ListQuery::minor($l->total, $l->currency),
            ]),
            'payments' => DB::table('payment_allocations as a')->join('payments as p', 'p.id', '=', 'a.payment_id')->where('a.invoice_id', $i->id)
                ->orderBy('p.created_at')->get(['p.id', 'p.method', 'p.status', 'p.verified_at', 'a.amount', 'a.currency'])
                ->map(fn ($p) => ['id' => $p->id, 'method' => $p->method, 'status' => $p->status, 'at' => $this->iso($p->verified_at), 'amount_minor' => ListQuery::minor($p->amount, $p->currency)]),
            // Order invoices are paid from their order; every other open invoice is paid here.
            'payment_methods' => app(PortalBillingController::class)->methodsFor($model = Invoice::query()->findOrFail($i->id)),
            'order_id' => $i->order_id,
            'kind' => $i->kind,
            'period_start' => $this->iso($i->period_start), 'period_end' => $this->iso($i->period_end),
            'credited_minor' => ListQuery::minor($i->amount_credited, $i->currency),
            'tax_breakdown' => InvoiceService::taxBreakdown($model),
            'credit_notes' => DB::table('credit_notes')->where('invoice_id', $i->id)->orderBy('issued_at')->get()
                ->map(fn ($c) => ['id' => $c->id, 'number' => $c->number, 'reason' => $c->reason, 'total_minor' => ListQuery::minor($c->total, $c->currency), 'issued_at' => $this->iso($c->issued_at), 'applied_to' => $c->applied_to]),
            'open_payment' => ($op = DB::table('payments as p')->join('payment_gateways as g', 'g.id', '=', 'p.payment_gateway_id')->where('p.invoice_id', $i->id)->whereNull('p.order_id')
                ->whereIn('p.status', ['initiated', 'pending'])->first(['p.id', 'p.method', 'p.reference', 'p.customer_submitted_at', 'g.instructions']))
                ? ['id' => $op->id, 'method' => $op->method, 'reference' => $op->reference, 'reported' => $op->customer_submitted_at !== null, 'instructions' => $op->method === 'bank_transfer' ? $op->instructions : null] : null,
            'can_manage' => $ctx->can('billing.manage'),
        ]);
    }

    public function payments(Request $request): Response
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('billing.view');
        $f = $request->validate([
            'status' => ['sometimes', 'nullable', Rule::in(['initiated', 'pending', 'succeeded', 'failed', 'refunded', 'partially_refunded', 'disputed', 'cancelled'])],
            'from' => ['sometimes', 'nullable', 'date'], 'to' => ['sometimes', 'nullable', 'date'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);
        $q = DB::table('payments as p')->join('payment_gateways as g', 'g.id', '=', 'p.payment_gateway_id')->where('p.organization_id', $ctx->organization->id)
            ->when($f['status'] ?? null, fn ($q, $s) => $q->where('p.status', $s))
            ->when($f['from'] ?? null, fn ($q, $d) => $q->where('p.created_at', '>=', CarbonImmutable::parse($d)->startOfDay()))
            ->when($f['to'] ?? null, fn ($q, $d) => $q->where('p.created_at', '<=', CarbonImmutable::parse($d)->endOfDay()))
            ->when($f['search'] ?? null, fn ($q, $s) => $q->where(fn ($w) => $w->where('p.gateway_txn_id', 'ilike', ListQuery::like($s))->orWhere('p.method', 'ilike', ListQuery::like($s))))
            ->select('p.*', 'g.name as gateway');
        ListQuery::sort($q, $request, ['created_at' => 'p.created_at', 'amount' => 'p.amount'], '-created_at');

        $row = fn ($p) => [
            'id' => $p->id, 'status' => $p->status, 'gateway' => $p->gateway, 'method' => $p->method, 'reference' => $p->gateway_txn_id,
            'amount_minor' => ListQuery::minor($p->amount, $p->currency), 'currency' => $p->currency,
            'created_at' => $this->iso($p->created_at), 'verified_at' => $this->iso($p->verified_at), 'failure_reason' => $p->failure_reason,
            'invoices' => DB::table('payment_allocations as a')->join('invoices as i', 'i.id', '=', 'a.invoice_id')->where('a.payment_id', $p->id)->pluck('i.number', 'i.id'),
        ];
        if (ListQuery::wantsCsv($request)) {
            return ListQuery::csv('payments', ['Date', 'Status', 'Gateway', 'Method', 'Reference', 'Currency', 'Amount', 'Invoices'], (function () use ($q) {
                foreach ($q->limit(ListQuery::CSV_LIMIT)->cursor() as $p) {
                    yield [$this->iso($p->created_at), $p->status, $p->gateway, $p->method, $p->gateway_txn_id, $p->currency, ListQuery::decimal($p->amount, $p->currency),
                        DB::table('payment_allocations as a')->join('invoices as i', 'i.id', '=', 'a.invoice_id')->where('a.payment_id', $p->id)->pluck('i.number')->implode(' ')];
                }
            })());
        }

        return ApiResponse::ok($q->paginate(ListQuery::perPage($request))->through($row));
    }

    /** Wallet balances and their ledger movements (credits increase the balance). */
    public function wallet(Request $request): Response
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('billing.view');
        $f = $request->validate(['currency' => ['sometimes', 'nullable', 'string', 'size:3'], 'from' => ['sometimes', 'nullable', 'date'], 'to' => ['sometimes', 'nullable', 'date']]);
        $wallets = DB::table('wallets')->where('organization_id', $ctx->organization->id)->orderBy('currency')->get();

        $q = DB::table('ledger_entries as e')->join('ledger_transactions as t', 't.id', '=', 'e.ledger_transaction_id')
            ->whereIn('e.wallet_id', $wallets->pluck('id'))
            ->when($f['currency'] ?? null, fn ($q, $c) => $q->where('e.currency', strtoupper($c)))
            ->when($f['from'] ?? null, fn ($q, $d) => $q->where('t.occurred_at', '>=', CarbonImmutable::parse($d)->startOfDay()))
            ->when($f['to'] ?? null, fn ($q, $d) => $q->where('t.occurred_at', '<=', CarbonImmutable::parse($d)->endOfDay()))
            ->orderByDesc('t.occurred_at')->orderByDesc('e.id')
            ->select('e.id', 'e.currency', 'e.debit', 'e.credit', 't.type', 't.description', 't.occurred_at');
        $row = fn ($e) => [
            'id' => $e->id, 'type' => $e->type, 'description' => $e->description, 'currency' => $e->currency, 'at' => $this->iso($e->occurred_at),
            // Wallet is a liability: a credit raises the customer's balance, a debit spends it.
            'amount_minor' => ListQuery::minor($e->credit, $e->currency) - ListQuery::minor($e->debit, $e->currency),
        ];
        if (ListQuery::wantsCsv($request)) {
            return ListQuery::csv('wallet-transactions', ['Date', 'Type', 'Description', 'Currency', 'Amount'], (function () use ($q) {
                foreach ($q->limit(ListQuery::CSV_LIMIT)->cursor() as $e) {
                    $signed = MoneyMath::of($e->credit, $e->currency)->minus(MoneyMath::of($e->debit, $e->currency));
                    yield [$this->iso($e->occurred_at), $e->type, $e->description, $e->currency, (string) MoneyMath::rounded($signed)->getAmount()];
                }
            })());
        }

        return ApiResponse::ok($q->paginate(ListQuery::perPage($request))->through($row), [
            'wallets' => $wallets->map(fn ($w) => ['currency' => $w->currency, 'balance_minor' => ListQuery::minor($w->balance, $w->currency), 'status' => $w->status]),
            'top_up_available' => self::paymentMethods() !== [],
            // Adding funds: methods that can take a deposit in each enabled currency (never the balance itself), and the limits.
            'deposit' => collect((array) config('nelsis.money.enabled_currencies'))->mapWithKeys(fn (string $cur) => [$cur => [
                'methods' => app(GatewayRegistry::class)->available($cur)->reject(fn ($g) => $g->driver === 'wallet')
                    ->map(fn ($g) => ['code' => $g->code, 'name' => $g->name, 'driver' => $g->driver, 'test_mode' => (bool) $g->test_mode, 'balance_minor' => null])->values()->all(),
                'limits' => WalletService::DEPOSIT_LIMITS[$cur] ?? null,
            ]])->all(),
            'can_manage' => $ctx->can('billing.manage'),
        ]);
    }

    public function subscriptions(Request $request): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('billing.view');
        $f = $request->validate(['status' => ['sometimes', 'nullable', Rule::in(['trialing', 'active', 'past_due', 'suspended', 'cancelled', 'expired'])], 'search' => ['sometimes', 'nullable', 'string', 'max:100']]);
        $q = DB::table('subscriptions as sub')->join('services as s', 's.id', '=', 'sub.service_id')->join('plans as pl', 'pl.id', '=', 's.plan_id')->join('products as p', 'p.id', '=', 's.product_id')
            ->where('sub.organization_id', $ctx->organization->id)
            ->when($f['status'] ?? null, fn ($q, $s) => $q->where('sub.status', $s))
            ->when($f['search'] ?? null, fn ($q, $s) => $q->where(fn ($w) => $w->where('s.label', 'ilike', ListQuery::like($s))->orWhere('pl.name', 'ilike', ListQuery::like($s))))
            ->select('sub.*', 's.label', 's.status as service_status', 'pl.name as plan', 'p.slug as product_slug', 'p.name as product');
        ListQuery::sort($q, $request, ['next_due_at' => 'sub.next_due_at', 'amount' => 'sub.amount'], 'next_due_at');

        return ApiResponse::ok($q->paginate(ListQuery::perPage($request))->through(fn ($r) => [
            'id' => $r->id, 'service_id' => $r->service_id, 'name' => $r->label ?? $r->plan, 'product' => $r->product, 'type' => ServiceTypes::of($r->product_slug),
            'plan' => $r->plan, 'status' => $r->status, 'service_status' => $r->service_status, 'cycle' => $r->cycle, 'currency' => $r->currency,
            'amount_minor' => ListQuery::minor($r->amount, $r->currency), 'auto_renew' => (bool) $r->auto_renew,
            'current_period_end' => $this->iso($r->current_period_end), 'next_due_at' => $this->iso($r->next_due_at), 'cancel_at' => $this->iso($r->cancel_at),
        ]), ['can_manage' => $ctx->can('billing.manage')]);
    }

    public function updateSubscription(Request $request, string $organization, string $subscription): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('billing.manage');
        $data = $request->validate(['auto_renew' => ['required', 'boolean']]);
        $sub = Subscription::query()->where('organization_id', $ctx->organization->id)->whereKey($subscription)->first()
            ?? throw ApiException::make('subscription.not_found', 'Subscription not found.', 404);
        if ($data['auto_renew'] && $sub->cancel_at !== null) {
            throw ApiException::make('subscription.cancellation_pending', 'This service is set to cancel. Withdraw the cancellation from the service page first.', 409);
        }
        $sub->update(['auto_renew' => $data['auto_renew']]);

        return ApiResponse::ok(['id' => $sub->id, 'auto_renew' => $sub->auto_renew]);
    }

    /** @return list<array{currency:string, amount_minor:int}> */
    public static function outstanding(string $orgId): array
    {
        return DB::table('invoices')->where('organization_id', $orgId)->whereIn('status', self::OPEN)
            ->selectRaw('currency, sum(total - amount_paid - amount_credited) as due')->groupBy('currency')->orderBy('currency')->get()
            ->map(fn ($r) => ['currency' => $r->currency, 'amount_minor' => (int) ListQuery::minor($r->due, $r->currency)])->all();
    }

    /** Gateways enabled for online payment. Empty until a gateway is contracted and configured. */
    public static function paymentMethods(): array
    {
        return DB::table('payment_gateways')->where('enabled', true)->orderBy('sort')->get(['code', 'name', 'currencies'])
            ->map(fn ($g) => ['code' => $g->code, 'name' => $g->name, 'currencies' => json_decode((string) $g->currencies, true)])->all();
    }

    /** @return array<string, mixed> */
    private function invoiceRow(object $i): array
    {
        $open = in_array($i->status, self::OPEN, true);

        return [
            'id' => $i->id, 'number' => $i->number, 'status' => $open && $i->due_at && CarbonImmutable::parse($i->due_at)->isPast() ? 'overdue' : $i->status,
            'currency' => $i->currency, 'total_minor' => ListQuery::minor($i->total, $i->currency),
            'balance_minor' => $i->status === 'void' ? 0 : ListQuery::minor($i->total, $i->currency) - ListQuery::minor($i->amount_paid, $i->currency) - ListQuery::minor($i->amount_credited ?? '0', $i->currency),
            'issued_at' => $this->iso($i->issued_at), 'due_at' => $this->iso($i->due_at), 'paid_at' => $this->iso($i->paid_at),
        ];
    }

    private function iso(?string $ts): ?string
    {
        return $ts ? $this->time->iso(CarbonImmutable::parse($ts)) : null;
    }
}

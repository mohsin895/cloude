<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Controllers\Admin;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Core\Support\Money\MoneyMath;
use App\Core\Support\Time\TimePresenter;
use App\Modules\Billing\Jobs\DeliverInvoice;
use App\Modules\Billing\Models\CreditNote;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\InvoiceLine;
use App\Modules\Billing\Services\InvoicePdf;
use App\Modules\Billing\Services\InvoiceService;
use App\Modules\Companies\Models\Organization;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Payments\Services\RefundService;
use App\Modules\Portal\Services\ListQuery;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Staff invoices: list, detail (with ledger postings), manual one-time invoices, issue, void, credit
 * notes, due-date extensions, resends, bank transfers and refunds for invoice payments. Issued invoices
 * are never edited; every correction is a credit note or a reversal, and is audited.
 */
final class InvoiceAdminController
{
    public function __construct(
        private readonly InvoiceService $invoices,
        private readonly PaymentService $payments,
        private readonly RefundService $refunds,
        private readonly AuditLogger $audit,
        private readonly TimePresenter $time,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['status' => ['nullable', 'string'], 'kind' => ['nullable', 'string'], 'q' => ['nullable', 'string', 'max:100'], 'organization_id' => ['nullable', 'string', 'size:26'],
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date']]);
        $q = Invoice::query()->with('organization:id,name')
            ->when($f['status'] ?? null, fn ($w, $s) => $w->whereIn('status', explode(',', $s)))
            ->when($f['kind'] ?? null, fn ($w, $k) => $w->whereIn('kind', explode(',', $k)))
            ->when($f['organization_id'] ?? null, fn ($w, $o) => $w->where('organization_id', $o))
            ->when($f['from'] ?? null, fn ($w, $d) => $w->where('issued_at', '>=', CarbonImmutable::parse($d)->startOfDay()))
            ->when($f['to'] ?? null, fn ($w, $d) => $w->where('issued_at', '<=', CarbonImmutable::parse($d)->endOfDay()))
            ->when(trim((string) ($f['q'] ?? '')), fn ($w, $t) => $w->where(fn ($x) => $x->where('number', 'ilike', ListQuery::like($t))->orWhereHas('organization', fn ($o) => $o->where('name', 'ilike', ListQuery::like($t)))))
            ->orderByRaw("status = 'draft' desc")->orderByDesc('issued_at')->orderByDesc('created_at');

        return ApiResponse::ok($q->paginate(ListQuery::perPage($request))->through(fn (Invoice $i) => $this->row($i) + ['organization' => $i->organization?->name]));
    }

    public function show(string $invoice): JsonResponse
    {
        $i = $this->find($invoice);

        return ApiResponse::ok($this->row($i) + [
            'organization' => DB::table('organizations')->where('id', $i->organization_id)->first(['id', 'name', 'country_code', 'tax_id', 'billing_email']),
            'billing_address' => $i->billing_address, 'customer' => $i->customer, 'notes' => $i->notes, 'order_id' => $i->order_id, 'subscription_id' => $i->subscription_id,
            'subtotal_minor' => MoneyMath::toMinor($i->subtotal), 'tax_minor' => MoneyMath::toMinor($i->tax_total), 'credited_minor' => MoneyMath::toMinor($i->amount_credited),
            'fx_rate' => $i->fx_rate, 'reporting_currency' => $i->reporting_currency, 'sent_at' => $i->sent_at ? $this->time->iso($i->sent_at) : null,
            'lines' => $i->lines()->orderBy('created_at')->get()->map(fn (InvoiceLine $l) => ['id' => $l->id, 'kind' => $l->kind, 'description' => $l->description,
                'quantity' => rtrim(rtrim((string) $l->quantity, '0'), '.'), 'unit_amount_minor' => MoneyMath::toMinor($l->unit_amount), 'tax_name' => $l->tax_name,
                'tax_rate_percent' => rtrim(rtrim((string) $l->tax_rate_percent, '0'), '.'), 'tax_inclusive' => $l->tax_inclusive, 'tax_minor' => MoneyMath::toMinor($l->tax_amount),
                'total_minor' => MoneyMath::toMinor($l->total), 'revenue_account' => $l->revenue_account,
                'period_start' => $l->period_start ? $this->time->iso($l->period_start) : null, 'period_end' => $l->period_end ? $this->time->iso($l->period_end) : null]),
            'tax_breakdown' => InvoiceService::taxBreakdown($i),
            'credit_notes' => CreditNote::query()->where('invoice_id', $i->id)->orderBy('issued_at')->get()->map(fn (CreditNote $c) => ['id' => $c->id, 'number' => $c->number,
                'kind' => $c->kind, 'applied_to' => $c->applied_to, 'reason' => $c->reason, 'total_minor' => MoneyMath::toMinor($c->total), 'issued_at' => $this->time->iso($c->issued_at)]),
            'payments' => Payment::query()->with('paymentGateway')->where('invoice_id', $i->id)->orderBy('created_at')->get()->map(fn (Payment $p) => ['id' => $p->id,
                'reference' => $p->reference, 'gateway' => $p->paymentGateway?->name, 'method' => $p->method, 'status' => $p->status, 'amount_minor' => MoneyMath::toMinor($p->amount),
                'verification_method' => $p->verification_method, 'verified_at' => $p->verified_at ? $this->time->iso($p->verified_at) : null, 'customer_reference' => $p->customer_reference,
                'needs_review' => $p->needs_review, 'review_reason' => $p->review_reason, 'order_id' => $p->order_id,
                'refundable_minor' => in_array($p->status, ['succeeded', 'partially_refunded'], true) ? MoneyMath::toMinor($this->refunds->refundable($p)) : 0]),
            'refunds' => Refund::query()->whereIn('payment_id', Payment::query()->where('invoice_id', $i->id)->select('id'))->orderBy('created_at')->get()
                ->map(fn (Refund $r) => ['id' => $r->id, 'payment_id' => $r->payment_id, 'amount_minor' => MoneyMath::toMinor($r->amount), 'status' => $r->status, 'reason' => $r->reason,
                    'destination' => $r->destination, 'gateway_ref' => $r->gateway_ref, 'requested_by' => DB::table('staff_users')->where('id', $r->requested_by_id)->value('name')]),
            'ledger' => DB::table('ledger_transactions as t')->where(fn ($q) => $q->where(['t.reference_type' => 'invoices', 't.reference_id' => $i->id])
                ->orWhereIn('t.reference_id', CreditNote::query()->where('invoice_id', $i->id)->select('id'))->orWhereIn('t.reference_id', Payment::query()->where('invoice_id', $i->id)->select('id')))
                ->orderBy('t.occurred_at')->get(['t.id', 't.type', 't.description', 't.occurred_at', 't.reverses_transaction_id'])
                ->map(fn ($t) => ['id' => $t->id, 'type' => $t->type, 'description' => $t->description, 'at' => $this->time->iso(CarbonImmutable::parse((string) $t->occurred_at)), 'reverses' => $t->reverses_transaction_id,
                    'entries' => DB::table('ledger_entries as e')->join('ledger_accounts as a', 'a.id', '=', 'e.ledger_account_id')->where('e.ledger_transaction_id', $t->id)
                        ->get(['a.code', 'a.name', 'e.debit', 'e.credit'])->map(fn ($e) => ['account' => "{$e->code} {$e->name}", 'debit_minor' => MoneyMath::toMinor(MoneyMath::of((string) $e->debit, $i->currency)),
                            'credit_minor' => MoneyMath::toMinor(MoneyMath::of((string) $e->credit, $i->currency))])]),
            'reminders' => DB::table('invoice_reminders')->where('invoice_id', $i->id)->orderBy('sent_at')->pluck('kind'),
        ]);
    }

    /** A manual one-time invoice: draft with lines, issued now unless `draft` is set. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'organization_id' => ['required', 'string', 'size:26', Rule::exists('organizations', 'id')],
            'currency' => ['required', 'string', 'size:3', Rule::in((array) config('nelsis.money.enabled_currencies'))],
            'lines' => ['required', 'array', 'min:1', 'max:50'],
            'lines.*.description' => ['required', 'string', 'max:250'], 'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:1000000'],
            'lines.*.unit_amount' => ['required', 'numeric', 'min:0', 'max:1000000000'], 'lines.*.tax_class' => ['nullable', 'string', 'max:32'],
            'lines.*.revenue_account' => ['nullable', Rule::in(['4000', '4100', '4200', '4300'])],
            'due_days' => ['nullable', 'integer', 'min:0', 'max:120'], 'notes' => ['nullable', 'string', 'max:2000'], 'draft' => ['sometimes', 'boolean'],
        ]);
        $staff = $this->staff($request);
        $invoice = DB::transaction(function () use ($data, $staff) {
            $org = Organization::query()->findOrFail($data['organization_id']);
            $inv = $this->invoices->draft($org, $data['currency'], ['kind' => 'one_time', 'notes' => $data['notes'] ?? null, 'created_by' => $staff->id]);
            foreach ($data['lines'] as $l) {
                $this->invoices->addLine($inv, ['description' => $l['description'], 'quantity' => (string) $l['quantity'], 'unit_amount' => MoneyMath::of((string) $l['unit_amount'], $data['currency']),
                    'tax_class' => $l['tax_class'] ?? 'standard', 'revenue_account' => $l['revenue_account'] ?? '4300']);
            }

            return ($data['draft'] ?? false) ? $inv : $this->invoices->issue($inv, now()->addDays((int) ($data['due_days'] ?? 7)));
        });
        $this->audit->record($invoice->status === 'draft' ? 'invoice.drafted' : 'invoice.issued', $invoice);

        return ApiResponse::created(['id' => $invoice->id, 'number' => $invoice->number, 'status' => $invoice->status]);
    }

    public function issue(Request $request, string $invoice): JsonResponse
    {
        $data = $request->validate(['due_days' => ['nullable', 'integer', 'min:0', 'max:120']]);
        $i = $this->invoices->issue($this->find($invoice), now()->addDays((int) ($data['due_days'] ?? 7)));
        $this->audit->record('invoice.issued', $i);

        return $this->show($i->id);
    }

    public function void(Request $request, string $invoice): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);
        $i = $this->find($invoice);
        if ($i->order_id) {
            throw ApiException::make('invoice.order', 'Order invoices are voided by cancelling the order.', 409);
        }
        $this->invoices->void($i, $data['reason']);
        $this->audit->record('invoice.voided', $i, null, null, ['reason' => $data['reason']]);

        return $i->status === 'draft' ? ApiResponse::noContent() : $this->show($i->id);
    }

    public function creditNote(Request $request, string $invoice): JsonResponse
    {
        $data = $request->validate(['amount_minor' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'min:5', 'max:500'], 'applied_to' => ['required', Rule::in(['invoice_balance', 'wallet'])]]);
        $note = $this->invoices->creditNote($this->find($invoice), (int) $data['amount_minor'], $data['reason'], $data['applied_to'], $this->staff($request));
        $this->audit->record('credit_note.issued', $note);

        return $this->show($invoice);
    }

    /** Give the customer more time: a later due date (open invoices) — the amount never changes. */
    public function extend(Request $request, string $invoice): JsonResponse
    {
        $data = $request->validate(['due_at' => ['required', 'date', 'after:now'], 'reason' => ['required', 'string', 'min:5', 'max:500']]);
        $i = $this->find($invoice);
        if (! in_array($i->status, ['unpaid', 'partially_paid', 'overdue'], true)) {
            throw ApiException::make('invoice.not_open', 'Only open invoices can be given more time.', 409);
        }
        $old = $i->due_at;
        $i->forceFill(['due_at' => CarbonImmutable::parse($data['due_at']), 'status' => $i->status === 'overdue' ? ($i->amount_paid->isPositive() ? 'partially_paid' : 'unpaid') : $i->status])->save();
        if ($i->subscription_id) {
            DB::table('subscriptions')->where('id', $i->subscription_id)->update(['grace_until' => CarbonImmutable::parse($data['due_at']), 'updated_at' => now()]);
        }
        $this->audit->record('invoice.due_extended', $i, ['due_at' => $old?->toIso8601String()], ['due_at' => $i->due_at?->toIso8601String()], ['reason' => $data['reason']]);

        return $this->show($i->id);
    }

    public function resend(string $invoice): JsonResponse
    {
        $i = $this->find($invoice);
        if (in_array($i->status, ['draft', 'void'], true)) {
            throw ApiException::make('invoice.not_sendable', 'Only issued invoices can be emailed.', 409);
        }
        DeliverInvoice::dispatch($i->id, true);

        return ApiResponse::accepted(['recipients' => DeliverInvoice::recipients($i->organization_id)]);
    }

    public function pdf(string $invoice): Response
    {
        $i = $this->find($invoice);

        return new Response(InvoicePdf::render($i), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.($i->number ?? 'draft-'.$i->id).'.pdf"', 'Cache-Control' => 'no-store, private']);
    }

    public function confirmTransfer(Request $request, string $invoice, string $payment): JsonResponse
    {
        $data = $request->validate(['amount_minor' => ['required', 'integer', 'min:1'], 'bank_reference' => ['required', 'string', 'min:3', 'max:100'], 'confirm' => ['accepted']],
            ['confirm.accepted' => 'Confirm that you have checked the bank statement.']);
        $p = $this->payment($invoice, $payment);
        $this->payments->staffConfirm($p, $this->staff($request), (int) $data['amount_minor'], $data['bank_reference'], null);
        $this->audit->record('payment.confirmed_by_staff', $p, null, ['amount_minor' => $data['amount_minor'], 'bank_reference' => $data['bank_reference']]);

        return $this->show($invoice);
    }

    public function rejectTransfer(Request $request, string $invoice, string $payment): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);
        $p = $this->payment($invoice, $payment);
        $this->payments->staffReject($p, $this->staff($request), $data['reason']);
        $this->audit->record('payment.rejected_by_staff', $p, null, null, ['reason' => $data['reason']]);

        return $this->show($invoice);
    }

    public function requestRefund(Request $request, string $invoice): JsonResponse
    {
        $data = $request->validate(['payment_id' => ['required', 'string', 'size:26'], 'amount_minor' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'], 'destination' => ['required', Rule::in(['original_method', 'wallet'])]]);
        $p = $this->payment($invoice, $data['payment_id']);
        if ($p->order_id) {
            throw ApiException::make('refund.use_order', 'Refund order payments from the order page.', 409);
        }
        $r = $this->refunds->request(null, $p, (int) $data['amount_minor'], $data['reason'], $data['destination'], $this->staff($request));
        $this->audit->record('refund.requested', $r);

        return $this->show($invoice);
    }

    public function decideRefund(Request $request, string $invoice, string $refund): JsonResponse
    {
        $data = $request->validate(['decision' => ['required', Rule::in(['approve', 'reject'])], 'note' => ['nullable', 'required_if:decision,reject', 'string', 'max:1000']]);
        $r = $this->refund($invoice, $refund);
        $data['decision'] === 'approve' ? $this->refunds->approve($r, $this->staff($request), $data['note'] ?? null) : $this->refunds->reject($r, $this->staff($request), (string) $data['note']);
        $this->audit->record('refund.'.$data['decision'].'d', $r);

        return $this->show($invoice);
    }

    public function refundSent(Request $request, string $invoice, string $refund): JsonResponse
    {
        $data = $request->validate(['reference' => ['required', 'string', 'min:3', 'max:191'], 'confirm' => ['accepted']], ['confirm.accepted' => 'Confirm that the money has been sent.']);
        $r = $this->refund($invoice, $refund);
        $this->refunds->markSent($r, $this->staff($request), $data['reference']);
        $this->audit->record('refund.sent', $r, null, ['reference' => $data['reference']]);

        return $this->show($invoice);
    }

    /** @return array<string, mixed> */
    private function row(Invoice $i): array
    {
        return ['id' => $i->id, 'number' => $i->number, 'kind' => $i->kind, 'status' => $i->status, 'currency' => $i->currency, 'total_minor' => MoneyMath::toMinor($i->total),
            'paid_minor' => MoneyMath::toMinor($i->amount_paid), 'balance_minor' => $i->status === 'void' ? 0 : MoneyMath::toMinor($i->total->minus($i->amount_paid)->minus($i->amount_credited)),
            'issued_at' => $i->issued_at ? $this->time->iso($i->issued_at) : null, 'due_at' => $i->due_at ? $this->time->iso($i->due_at) : null,
            'period_start' => $i->period_start ? $this->time->iso($i->period_start) : null, 'period_end' => $i->period_end ? $this->time->iso($i->period_end) : null];
    }

    private function find(string $id): Invoice
    {
        $i = preg_match('/^[0-9a-z]{26}$/', $id) ? Invoice::query()->find($id) : Invoice::query()->where('number', strtoupper($id))->first();

        return $i ?? throw ApiException::make('invoice.not_found', 'Invoice not found.', 404);
    }

    private function payment(string $invoice, string $payment): Payment
    {
        return Payment::query()->where(['invoice_id' => $this->find($invoice)->id, 'id' => $payment])->first() ?? throw ApiException::make('payments.not_found', 'Payment not found.', 404);
    }

    private function refund(string $invoice, string $refund): Refund
    {
        return Refund::query()->whereKey($refund)->whereIn('payment_id', Payment::query()->where('invoice_id', $this->find($invoice)->id)->select('id'))->first()
            ?? throw ApiException::make('refund.not_found', 'Refund not found.', 404);
    }

    private function staff(Request $request): StaffUser
    {
        /** @var StaffUser $s */
        $s = $request->user();

        return $s;
    }
}

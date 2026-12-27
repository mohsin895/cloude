<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Admin;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Core\Support\Money\MoneyMath;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Payments\Models\GatewayWebhookEvent;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Services\GatewayRegistry;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Payments\Services\RefundService;
use App\Modules\Portal\Services\ListQuery;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Payment review for staff: every payment across customers and providers with its provider status, the
 * notifications received for it, its refunds, and the actions that settle doubt — ask the provider again, or
 * clear a review with a written reason. Confirming and rejecting bank transfers stays with the order and invoice consoles.
 */
final class PaymentAdminController
{
    public function __construct(private readonly PaymentService $payments, private readonly RefundService $refunds, private readonly AuditLogger $audit) {}

    public function index(Request $request): JsonResponse
    {
        $f = $request->validate([
            'status' => ['sometimes', 'nullable', Rule::in(['initiated', 'pending', 'succeeded', 'failed', 'refunded', 'partially_refunded', 'disputed', 'cancelled'])],
            'gateway' => ['sometimes', 'nullable', 'string', 'max:40'], 'review' => ['sometimes', 'nullable', 'boolean'], 'livemode' => ['sometimes', 'nullable', 'boolean'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'], 'from' => ['sometimes', 'nullable', 'date'], 'to' => ['sometimes', 'nullable', 'date'],
        ]);
        $q = DB::table('payments as p')->join('payment_gateways as g', 'g.id', '=', 'p.payment_gateway_id')->join('organizations as o', 'o.id', '=', 'p.organization_id')
            ->leftJoin('orders as ord', 'ord.id', '=', 'p.order_id')->leftJoin('invoices as inv', 'inv.id', '=', 'p.invoice_id')
            ->when($f['status'] ?? null, fn ($q, $v) => $q->where('p.status', $v))
            ->when($f['gateway'] ?? null, fn ($q, $v) => $q->where('g.code', $v))
            ->when(array_key_exists('review', $f) && $f['review'] !== null, fn ($q) => $q->where('p.needs_review', (bool) $f['review']))
            ->when(array_key_exists('livemode', $f) && $f['livemode'] !== null, fn ($q) => $q->where('p.livemode', (bool) $f['livemode']))
            ->when($f['from'] ?? null, fn ($q, $v) => $q->where('p.created_at', '>=', CarbonImmutable::parse($v)->startOfDay()))
            ->when($f['to'] ?? null, fn ($q, $v) => $q->where('p.created_at', '<=', CarbonImmutable::parse($v)->endOfDay()))
            ->when($f['search'] ?? null, fn ($q, $s) => $q->where(fn ($w) => $w->where('p.reference', 'ilike', ListQuery::like($s))->orWhere('p.gateway_txn_id', 'ilike', ListQuery::like($s))
                ->orWhere('o.name', 'ilike', ListQuery::like($s))->orWhere('ord.number', 'ilike', ListQuery::like($s))->orWhere('inv.number', 'ilike', ListQuery::like($s))))
            ->select('p.*', 'g.code as gateway_code', 'g.name as gateway_name', 'o.name as organization_name', 'ord.number as order_number', 'inv.number as invoice_number');
        ListQuery::sort($q, $request, ['created_at' => 'p.created_at', 'amount' => 'p.amount'], '-created_at');

        $counts = DB::table('payments')->selectRaw("count(*) filter (where needs_review) as review, count(*) filter (where status in ('initiated','pending') and not needs_review) as open, count(*) filter (where status = 'failed' and created_at > now() - interval '7 days') as failed_week")->first();

        return ApiResponse::ok($q->paginate(ListQuery::perPage($request))->through(fn ($p) => $this->row($p)),
            ['summary' => ['needs_review' => (int) $counts->review, 'open' => (int) $counts->open, 'failed_7d' => (int) $counts->failed_week]]);
    }

    public function show(string $payment): JsonResponse
    {
        $p = Payment::query()->with('paymentGateway')->findOrFail($payment);
        $row = DB::table('payments as p')->join('organizations as o', 'o.id', '=', 'p.organization_id')->leftJoin('orders as ord', 'ord.id', '=', 'p.order_id')->leftJoin('invoices as inv', 'inv.id', '=', 'p.invoice_id')
            ->where('p.id', $p->id)->select('p.*', 'o.name as organization_name', 'ord.number as order_number', 'inv.number as invoice_number', 'o.id as org_id')->first();
        $g = $p->paymentGateway;
        $events = GatewayWebhookEvent::query()->where('payment_id', $p->id)->orderByDesc('received_at')->limit(50)->get()
            ->map(fn (GatewayWebhookEvent $e) => ['id' => $e->id, 'event_id' => $e->event_id, 'type' => $e->event_type, 'signature_valid' => $e->signature_valid, 'received_at' => $e->received_at->toIso8601String(),
                'processed_at' => $e->processed_at?->toIso8601String(), 'error' => $e->processing_error]);
        $refunds = Refund::query()->where('payment_id', $p->id)->orderBy('created_at')->get()->map(fn (Refund $r) => [
            'id' => $r->id, 'status' => $r->status, 'amount' => MoneyMath::toProviderDecimal($r->amount), 'currency' => $r->currency, 'destination' => $r->destination, 'reason' => $r->reason,
            'gateway_status' => $r->gateway_status, 'gateway_ref' => $r->gateway_ref, 'failure_reason' => $r->failure_reason, 'needs_review' => $r->needs_review, 'attempts' => $r->attempts,
            'created_at' => $r->created_at?->toIso8601String(), 'processed_at' => $r->processed_at?->toIso8601String(),
        ]);

        return ApiResponse::ok([
            'payment' => $this->row($row) + [
                'organization_id' => $row->org_id, 'order_id' => $p->order_id, 'invoice_id' => $p->invoice_id, 'provider_ids' => array_diff_key((array) $p->provider_data, ['return_base' => true]),
                'verification_method' => $p->verification_method, 'failure_reason' => $p->failure_reason, 'raw' => $p->raw_payload, 'attempt' => $p->attempt, 'reconcile_attempts' => $p->reconcile_attempts,
                'refundable' => MoneyMath::toProviderDecimal($this->refunds->refundable($p)),
            ],
            'gateway' => ['code' => $g->code, 'name' => $g->name, 'driver' => $g->driver, 'test_mode' => $g->test_mode, 'health_status' => $g->health_status, 'online' => app(GatewayRegistry::class)->provider($g) !== null,
                'refunds_by_api' => $this->refunds->providerCanRefund($p)],
            'events' => $events, 'refunds' => $refunds,
        ]);
    }

    /** Ask the provider about this payment right now. */
    public function recheck(Request $request, string $payment): JsonResponse
    {
        $p = Payment::query()->findOrFail($payment);
        $before = $p->status;
        $p = $this->payments->recheck($p);
        $this->audit->record('payment.rechecked', $p, ['status' => $before], ['status' => $p->status]);

        return $this->show($p->id);
    }

    public function clearReview(Request $request, string $payment): JsonResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'min:5', 'max:500']]);
        $p = Payment::query()->findOrFail($payment);
        if (! $p->needs_review) {
            throw ApiException::make('payments.not_in_review', 'This payment is not waiting for review.', 409);
        }
        $p->forceFill(['needs_review' => false])->save();
        $this->audit->record('payment.review_cleared', $p, null, null, ['note' => $data['note']]);

        return $this->show($p->id);
    }

    /** Notifications received from providers (rejected, unmatched and failed ones first when filtered). */
    public function events(Request $request): JsonResponse
    {
        $f = $request->validate(['gateway' => ['sometimes', 'nullable', 'string', 'max:40'], 'problems' => ['sometimes', 'nullable', 'boolean']]);
        $q = DB::table('gateway_webhook_events as e')->join('payment_gateways as g', 'g.id', '=', 'e.payment_gateway_id')->leftJoin('payments as p', 'p.id', '=', 'e.payment_id')
            ->when($f['gateway'] ?? null, fn ($q, $v) => $q->where('g.code', $v))
            ->when(! empty($f['problems']), fn ($q) => $q->where(fn ($w) => $w->where('e.signature_valid', false)->orWhereNotNull('e.processing_error')->orWhereNull('e.processed_at')))
            ->select('e.id', 'e.event_id', 'e.event_type', 'e.signature_valid', 'e.received_at', 'e.processed_at', 'e.processing_error', 'e.payment_id', 'g.code as gateway', 'p.reference')
            ->orderByDesc('e.received_at');

        return ApiResponse::ok($q->paginate(ListQuery::perPage($request))->through(fn ($e) => [
            'id' => $e->id, 'event_id' => $e->event_id, 'type' => $e->event_type, 'gateway' => $e->gateway, 'signature_valid' => (bool) $e->signature_valid, 'payment_id' => $e->payment_id, 'reference' => $e->reference,
            'received_at' => CarbonImmutable::parse($e->received_at)->toIso8601String(), 'processed_at' => $e->processed_at ? CarbonImmutable::parse($e->processed_at)->toIso8601String() : null, 'error' => $e->processing_error,
        ]));
    }

    /** Try a provider refund again after the cause of the failure was fixed. */
    public function retryRefund(Request $request, string $refund): JsonResponse
    {
        $r = Refund::query()->findOrFail($refund);
        /** @var StaffUser $staff */
        $staff = $request->user();
        $this->refunds->retryProvider($r, $staff);
        $this->audit->record('refund.retried', $r);

        return $this->show($r->payment_id);
    }

    /** @return array<string, mixed> */
    private function row(object $p): array
    {
        return [
            'id' => $p->id, 'reference' => $p->reference, 'status' => $p->status, 'gateway' => $p->gateway_code ?? null, 'gateway_name' => $p->gateway_name ?? null, 'method' => $p->method,
            'amount' => MoneyMath::toProviderDecimal(MoneyMath::rounded(MoneyMath::of((string) $p->amount, $p->currency))), 'currency' => $p->currency,
            'livemode' => (bool) $p->livemode, 'needs_review' => (bool) $p->needs_review, 'review_reason' => $p->review_reason, 'provider_status' => $p->provider_status, 'gateway_txn_id' => $p->gateway_txn_id,
            'organization' => $p->organization_name ?? null, 'order_number' => $p->order_number ?? null, 'invoice_number' => $p->invoice_number ?? null,
            'created_at' => CarbonImmutable::parse($p->created_at)->toIso8601String(), 'verified_at' => $p->verified_at ? CarbonImmutable::parse($p->verified_at)->toIso8601String() : null,
            'provider_checked_at' => $p->provider_checked_at ? CarbonImmutable::parse($p->provider_checked_at)->toIso8601String() : null,
        ];
    }
}

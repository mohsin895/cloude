<?php

declare(strict_types=1);

namespace App\Modules\Orders\Http\Controllers\Admin;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Orders\Jobs\StartFulfilment;
use App\Modules\Orders\Models\Cart;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Orders\Services\Fulfilment;
use App\Modules\Orders\Services\OrderActions;
use App\Modules\Orders\Services\OrderPresenter;
use App\Modules\Orders\Services\OrderStateMachine;
use App\Modules\Orders\Services\OrderTrace;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Payments\Services\RefundService;
use App\Modules\Portal\Services\ListQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Staff order management. Every intervention needs a reason, is checked against the order state
 * machine, and is written to the order timeline and the audit log. Permissions per route:
 * orders.view, orders.manage (cancel, hold, notes), payments.verify (bank transfers), services.manage
 * (provisioning), refunds.request and refunds.approve (two different people).
 */
final class OrderAdminController
{
    public function __construct(
        private readonly OrderPresenter $present,
        private readonly OrderActions $actions,
        private readonly Fulfilment $fulfilment,
        private readonly PaymentService $payments,
        private readonly RefundService $refunds,
        private readonly AuditLogger $audit,
    ) {}

    public function overview(): JsonResponse
    {
        $counts = Order::query()->select('status', DB::raw('count(*) as n'))->groupBy('status')->pluck('n', 'status');

        return ApiResponse::ok([
            'by_status' => collect(OrderStateMachine::STATUSES)->mapWithKeys(fn ($s) => [$s => (int) ($counts[$s] ?? 0)]),
            'needs_action' => [
                'transfers_to_verify' => Payment::query()->where('status', 'pending')->whereNotNull('customer_submitted_at')->count(),
                'payments_in_review' => Payment::query()->where('needs_review', true)->count(),
                'manual_provisioning' => DB::table('provisioning_jobs')->where('action', 'create')->where('status', 'queued')->count(),
                'failed_orders' => (int) ($counts['failed'] ?? 0),
                'on_hold' => Order::query()->whereNotNull('held_at')->whereNotIn('status', ['cancelled', 'refunded'])->count(),
                'refunds_to_approve' => Refund::query()->where('status', 'requested')->count(),
                'refunds_to_send' => Refund::query()->where('status', 'approved')->where('destination', 'original_method')->count(),
            ],
            'carts' => [
                'active' => Cart::query()->where('status', 'active')->whereHas('items')->count(),
                'idle_24h' => Cart::query()->where('status', 'active')->whereHas('items')->where('last_activity_at', '<', now()->subDay())->count(),
                'abandoned_30d' => Cart::query()->where('status', 'abandoned')->where('updated_at', '>', now()->subDays(30))->count(),
                'converted_30d' => Cart::query()->where('status', 'converted')->where('updated_at', '>', now()->subDays(30))->count(),
            ],
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $q = Order::query()->withCount('items')->with('organization:id,name')
            ->when($request->query('status'), fn ($w, $s) => $w->whereIn('status', array_intersect(explode(',', (string) $s), OrderStateMachine::STATUSES)))
            ->when($request->query('queue'), fn ($w, $queue) => match ($queue) {
                'held' => $w->whereNotNull('held_at')->whereNotIn('status', ['cancelled', 'refunded']),
                'transfers' => $w->whereHas('payments', fn ($p) => $p->where('status', 'pending')->whereNotNull('customer_submitted_at')),
                'review' => $w->whereHas('payments', fn ($p) => $p->where('needs_review', true)),
                'provisioning' => $w->whereHas('items', fn ($i) => $i->where('status', 'provisioning')),
                'refunds' => $w->whereHas('refunds', fn ($r) => $r->whereIn('status', ['requested', 'approved'])),
                default => $w,
            })
            ->when(trim((string) $request->query('q')), function ($w, $term) {
                $like = ListQuery::like($term);
                $w->where(fn ($x) => $x->where('number', 'ilike', $like)->orWhereRaw("contact->>'email' ilike ?", [$like])
                    ->orWhereHas('organization', fn ($o) => $o->where('name', 'ilike', $like))
                    ->orWhereHas('payments', fn ($p) => $p->where('reference', 'ilike', $like)->orWhere('customer_reference', 'ilike', $like)));
            })
            ->orderByDesc('created_at');

        return ApiResponse::ok($q->paginate(ListQuery::perPage($request))->through(fn (Order $o) => $this->present->summary($o) + [
            'organization' => $o->organization?->name, 'contact_email' => $o->contact['email'] ?? null,
        ]));
    }

    public function trace(string $order, OrderTrace $trace): JsonResponse
    {
        return ApiResponse::ok($trace->for($this->find($order)));
    }

    public function show(string $order): JsonResponse
    {
        return ApiResponse::ok($this->present->detail($this->find($order), true));
    }

    public function cancel(Request $request, string $order): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);
        $o = $this->actions->cancel($this->find($order), $data['reason'], $this->staff($request), 'staff');
        $this->audit->record('order.cancelled', $o, null, null, ['reason' => $data['reason']]);

        return $this->show($o->id);
    }

    public function hold(Request $request, string $order): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);
        $o = $this->actions->hold($this->find($order), $data['reason'], $this->staff($request));
        $this->audit->record('order.held', $o, null, null, ['reason' => $data['reason']]);

        return $this->show($o->id);
    }

    public function release(Request $request, string $order): JsonResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);
        $r = $this->actions->release($this->find($order), $this->staff($request), $data['note'] ?? null);
        $this->audit->record('order.released', $r['order']);
        if ($r['resume']) {
            StartFulfilment::dispatch($r['order']->id);
        }

        return $this->show($r['order']->id);
    }

    public function note(Request $request, string $order): JsonResponse
    {
        $data = $request->validate(['text' => ['required', 'string', 'max:2000'], 'customer_visible' => ['sometimes', 'boolean']]);
        $this->actions->note($this->find($order), $data['text'], $this->staff($request), (bool) ($data['customer_visible'] ?? false));

        return $this->show($order);
    }

    public function completeItem(Request $request, string $order, string $item): JsonResponse
    {
        $data = $request->validate([
            'provider_ref' => ['nullable', 'string', 'max:191'], 'label' => ['nullable', 'string', 'max:160'],
            'registrar_ref' => ['nullable', 'string', 'max:120'], 'expires_at' => ['nullable', 'date', 'after:today'],
            'note' => ['nullable', 'string', 'max:1000'], 'confirm' => ['accepted'],
        ], ['confirm.accepted' => 'Confirm that the service is set up and working at the provider.']);
        $i = $this->item($order, $item);
        $this->fulfilment->completeItem($i, $data, $this->staff($request), $data['note'] ?? null);
        $this->audit->record('order.item_completed', $i, null, ['provider_ref' => $data['provider_ref'] ?? null]);

        return $this->show($order);
    }

    public function failItem(Request $request, string $order, string $item): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:1000']]);
        $i = $this->item($order, $item);
        $this->fulfilment->failItem($i, $data['reason'], $this->staff($request));
        $this->audit->record('order.item_failed', $i, null, null, ['reason' => $data['reason']]);

        return $this->show($order);
    }

    public function retryItem(Request $request, string $order, string $item): JsonResponse
    {
        $i = $this->item($order, $item);
        $this->fulfilment->retryItem($i, $this->staff($request));
        $this->audit->record('order.item_retried', $i);

        return $this->show($order);
    }

    public function confirmPayment(Request $request, string $order, string $payment): JsonResponse
    {
        $data = $request->validate([
            'amount_minor' => ['required', 'integer', 'min:1'], 'bank_reference' => ['required', 'string', 'min:3', 'max:100'],
            'note' => ['nullable', 'string', 'max:500'], 'confirm' => ['accepted'],
        ], ['confirm.accepted' => 'Confirm that you have checked the bank statement.']);
        $p = $this->payment($order, $payment);
        $this->payments->staffConfirm($p, $this->staff($request), (int) $data['amount_minor'], $data['bank_reference'], $data['note'] ?? null);
        $this->audit->record('payment.confirmed_by_staff', $p, null, ['amount_minor' => $data['amount_minor'], 'bank_reference' => $data['bank_reference']]);

        return $this->show($order);
    }

    public function rejectPayment(Request $request, string $order, string $payment): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);
        $p = $this->payment($order, $payment);
        $this->payments->staffReject($p, $this->staff($request), $data['reason']);
        $this->audit->record('payment.rejected_by_staff', $p, null, null, ['reason' => $data['reason']]);

        return $this->show($order);
    }

    /** Clear a review flag after checking a payment (does not change money). */
    public function clearReview(Request $request, string $order, string $payment): JsonResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'min:5', 'max:500']]);
        $p = $this->payment($order, $payment);
        $p->forceFill(['needs_review' => false])->save();
        OrderStateMachine::event($p->order_id ?? $order, 'payment.reviewed', 'Payment review cleared: '.$data['note'], ['payment_id' => $p->id], internal: true, actor: $this->staff($request));
        $this->audit->record('payment.review_cleared', $p, null, null, ['note' => $data['note']]);

        return $this->show($order);
    }

    public function requestRefund(Request $request, string $order): JsonResponse
    {
        $data = $request->validate([
            'payment_id' => ['required', 'string', 'size:26'], 'amount_minor' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'], 'destination' => ['required', Rule::in(['original_method', 'wallet'])],
        ]);
        $o = $this->find($order);
        $r = $this->refunds->request($o, $this->payment($order, $data['payment_id']), (int) $data['amount_minor'], $data['reason'], $data['destination'], $this->staff($request));
        $this->audit->record('refund.requested', $r);

        return $this->show($order);
    }

    public function decideRefund(Request $request, string $order, string $refund): JsonResponse
    {
        $data = $request->validate(['decision' => ['required', Rule::in(['approve', 'reject'])], 'note' => ['nullable', 'required_if:decision,reject', 'string', 'max:1000']]);
        $r = $this->refund($order, $refund);
        $data['decision'] === 'approve' ? $this->refunds->approve($r, $this->staff($request), $data['note'] ?? null) : $this->refunds->reject($r, $this->staff($request), (string) $data['note']);
        $this->audit->record('refund.'.$data['decision'].'d', $r);

        return $this->show($order);
    }

    public function refundSent(Request $request, string $order, string $refund): JsonResponse
    {
        $data = $request->validate(['reference' => ['required', 'string', 'min:3', 'max:191'], 'confirm' => ['accepted']],
            ['confirm.accepted' => 'Confirm that the money has been sent.']);
        $r = $this->refund($order, $refund);
        $this->refunds->markSent($r, $this->staff($request), $data['reference']);
        $this->audit->record('refund.sent', $r, null, ['reference' => $data['reference']]);

        return $this->show($order);
    }

    private function find(string $id): Order
    {
        $o = preg_match('/^[0-9a-z]{26}$/', $id) ? Order::query()->find($id) : Order::query()->where('number', strtoupper($id))->first();

        return $o ?? throw ApiException::make('order.not_found', 'Order not found.', 404);
    }

    private function item(string $order, string $item): OrderItem
    {
        return OrderItem::query()->where(['order_id' => $this->find($order)->id, 'id' => $item])->first() ?? throw ApiException::make('order.item_not_found', 'Item not found.', 404);
    }

    private function payment(string $order, string $payment): Payment
    {
        return Payment::query()->where(['order_id' => $this->find($order)->id, 'id' => $payment])->first() ?? throw ApiException::make('payments.not_found', 'Payment not found.', 404);
    }

    private function refund(string $order, string $refund): Refund
    {
        return Refund::query()->where(['order_id' => $this->find($order)->id, 'id' => $refund])->first() ?? throw ApiException::make('refund.not_found', 'Refund not found.', 404);
    }

    private function staff(Request $request): StaffUser
    {
        /** @var StaffUser $staff */
        $staff = $request->user();

        return $staff;
    }
}

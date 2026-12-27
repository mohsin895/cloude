<?php

declare(strict_types=1);

namespace App\Modules\Orders\Services;

use App\Core\Support\Money\MoneyMath;
use App\Core\Support\Time\TimePresenter;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Orders\Models\OrderStatusHistory;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Services\RefundService;
use Illuminate\Support\Facades\DB;

/** One shape for an order, for the customer portal (staff = false) and the admin console (staff = true). */
final class OrderPresenter
{
    public function __construct(private readonly TimePresenter $time) {}

    /** @return array<string, mixed> */
    public function summary(Order $o): array
    {
        return [
            'id' => $o->id, 'number' => $o->number, 'status' => $o->status, 'status_label' => OrderStateMachine::LABELS[$o->status] ?? $o->status,
            'currency' => $o->currency, 'total_minor' => MoneyMath::toMinor($o->total), 'renewal_total_minor' => MoneyMath::toMinor($o->renewal_total),
            'placed_at' => $o->placed_at ? $this->time->iso($o->placed_at) : null,
            'payment_due_at' => $o->payment_due_at ? $this->time->iso($o->payment_due_at) : null,
            'payment_method' => $o->payment_method, 'on_hold' => $o->held_at !== null,
            'item_count' => (int) ($o->getAttributes()['items_count'] ?? $o->items()->count()),
        ];
    }

    /** @return array<string, mixed> */
    public function detail(Order $o, bool $staff): array
    {
        $items = $o->items()->orderBy('created_at')->get();
        $services = DB::table('order_item_services as l')->join('services as s', 's.id', '=', 'l.service_id')->whereIn('l.order_item_id', $items->pluck('id'))
            ->orderBy('l.instance')->get(['l.order_item_id', 'l.instance', 's.id', 's.status', 's.label', 's.provider_ref'])->groupBy('order_item_id');
        $jobs = $staff ? DB::table('provisioning_jobs')->whereIn('service_id', $services->flatten()->pluck('id'))->orderBy('created_at')->get()->groupBy('service_id') : collect();
        $locations = DB::table('locations')->whereIn('id', $items->pluck('location_id')->filter())->pluck('city', 'id');
        $invoice = $o->invoice()->first();
        $payments = Payment::query()->with('paymentGateway')->where('order_id', $o->id)->orderBy('attempt')->get();
        $open = $payments->first(fn (Payment $p) => in_array($p->status, ['initiated', 'pending'], true));

        $timeline = OrderStatusHistory::query()->where('order_id', $o->id)->get()->map(fn (OrderStatusHistory $h) => [
            'id' => $h->id, 'at' => $this->time->iso($h->created_at), 'type' => 'status', 'status' => $h->to_status,
            'message' => $h->from_status === null ? 'Order placed' : 'Status: '.(OrderStateMachine::LABELS[$h->to_status] ?? $h->to_status),
            'detail' => $staff ? $h->reason : null, 'internal' => false, 'actor' => $staff ? $h->actor_type : null,
        ])->concat(OrderEvent::query()->where('order_id', $o->id)->when(! $staff, fn ($q) => $q->where('internal', false))->get()->map(fn (OrderEvent $e) => [
            'id' => $e->id, 'at' => $this->time->iso($e->created_at), 'type' => $e->type, 'status' => null, 'message' => $e->message,
            'detail' => null, 'internal' => $e->internal, 'actor' => $staff ? $e->actor_type : null,
        ]))->sortBy('id')->map(fn (array $e) => array_diff_key($e, ['id' => true]))->values()->all(); // ULIDs order by creation time

        $m = fn ($money) => MoneyMath::toMinor($money);
        $data = $this->summary($o) + [
            'subtotal_minor' => $m($o->subtotal), 'discount_minor' => $m($o->discount_total), 'tax_minor' => $m($o->tax_total),
            'coupon_code' => $o->coupon_code, 'country' => $o->country,
            'contact' => $o->contact, 'company' => $o->company, 'billing_address' => $o->billing_address,
            'terms' => ['version' => $o->terms_version, 'accepted_at' => $this->time->iso($o->terms_accepted_at)],
            'paid_at' => $o->paid_at ? $this->time->iso($o->paid_at) : null,
            'activated_at' => $o->activated_at ? $this->time->iso($o->activated_at) : null,
            'cancelled_at' => $o->cancelled_at ? $this->time->iso($o->cancelled_at) : null, 'cancel_reason' => $o->cancel_reason,
            'items' => $items->map(fn (OrderItem $i) => [
                'id' => $i->id, 'kind' => $i->kind, 'description' => $i->description, 'status' => $i->status, 'quantity' => $i->quantity,
                'cycle' => $i->cycle, 'years' => $i->years, 'domain' => $i->domain, 'location' => $i->location_id ? $locations->get($i->location_id) : null,
                'config' => $i->config, 'lines' => $i->lines, 'total_minor' => $m($i->total), 'tax_minor' => $m($i->tax), 'discount_minor' => $m($i->discount),
                'renewal_minor' => $m($i->renewal_amount), 'failure_reason' => $staff ? $i->failure_reason : null,
                'services' => $services->get($i->id, collect())->map(fn ($s) => ['id' => $s->id, 'instance' => $s->instance, 'status' => $s->status, 'label' => $s->label]
                    + ($staff ? ['provider_ref' => $s->provider_ref, 'jobs' => $jobs->get($s->id, collect())->map(fn ($j) => [
                        'id' => $j->id, 'action' => $j->action, 'status' => $j->status, 'attempts' => $j->attempts, 'error' => $j->error,
                        'manual' => str_contains((string) $j->response, '"manual"'), 'created_at' => $this->time->iso(new \DateTimeImmutable((string) $j->created_at)),
                    ])->values()] : []))->values(),
            ])->values(),
            'invoice' => $invoice ? ['id' => $invoice->id, 'number' => $invoice->number, 'status' => $invoice->status, 'total_minor' => $m($invoice->total), 'paid_minor' => $m($invoice->amount_paid)] : null,
            'payments' => $payments->map(fn (Payment $p) => [
                'id' => $p->id, 'reference' => $p->reference, 'attempt' => $p->attempt, 'method' => $p->method, 'gateway' => $p->paymentGateway?->name,
                'status' => $p->status, 'amount_minor' => $m($p->amount), 'currency' => $p->currency, 'failure_reason' => $p->failure_reason,
                'created_at' => $this->time->iso($p->created_at), 'verified_at' => $p->verified_at ? $this->time->iso($p->verified_at) : null,
                'customer_reference' => $p->customer_reference, 'reported_at' => $p->customer_submitted_at ? $this->time->iso($p->customer_submitted_at) : null,
            ] + ($staff ? ['verification_method' => $p->verification_method, 'gateway_txn_id' => $p->gateway_txn_id, 'needs_review' => $p->needs_review,
                'review_reason' => $p->review_reason, 'refundable_minor' => in_array($p->status, ['succeeded', 'partially_refunded'], true) ? $m(app(RefundService::class)->refundable($p)) : 0] : []))->values(),
            'open_payment' => $open ? [
                'id' => $open->id, 'method' => $open->method, 'reference' => $open->reference, 'status' => $open->status,
                'instructions' => $open->method === 'bank_transfer' ? $open->paymentGateway?->instructions : null,
                'reported' => $open->customer_submitted_at !== null,
            ] : null,
            'can_pay' => in_array($o->status, ['pending', 'awaiting_payment'], true) && ! $o->held_at && (! $open || ! $open->customer_submitted_at)
                && (! $o->payment_due_at || $o->payment_due_at->isFuture()),
            'can_cancel' => in_array($o->status, ['pending', 'awaiting_payment'], true) && (! $open || ! $open->customer_submitted_at),
            'timeline' => $timeline,
        ];
        if ($staff) {
            $data += [
                'organization' => DB::table('organizations')->where('id', $o->organization_id)->first(['id', 'name', 'slug', 'status']),
                'placed_by' => DB::table('users')->where('id', $o->placed_by)->first(['id', 'name', 'email']),
                'ip' => $o->ip, 'user_agent' => $o->user_agent,
                'hold' => $o->held_at ? ['at' => $this->time->iso($o->held_at), 'reason' => $o->hold_reason] : null,
                'refunds' => Refund::query()->where('order_id', $o->id)->orderBy('created_at')->get()->map(fn (Refund $r) => [
                    'id' => $r->id, 'payment_id' => $r->payment_id, 'amount_minor' => $m($r->amount), 'status' => $r->status, 'reason' => $r->reason,
                    'destination' => $r->destination, 'gateway_ref' => $r->gateway_ref, 'decision_note' => $r->decision_note,
                    'requested_by' => $r->requested_by_id ? DB::table('staff_users')->where('id', $r->requested_by_id)->value('name') : null,
                    'approved_by' => $r->approved_by ? DB::table('staff_users')->where('id', $r->approved_by)->value('name') : null,
                    'created_at' => $this->time->iso($r->created_at),
                ])->values(),
                'transitions' => OrderStateMachine::TRANSITIONS[$o->status] ?? [],
            ];
        }

        return $data;
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Orders\Services;

use App\Core\Exceptions\ApiException;
use App\Core\Outbox\OutboxEvent;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Orders\Models\OrderStatusHistory;
use Brick\Math\BigDecimal;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * The only way an order's status changes.
 *
 *   pending ──► awaiting_payment ──► paid ──► processing ──► provisioning ──► active
 *      │               │               │           │               │             │
 *      └───────────────┴─► cancelled   └─► refunded ◄──────── failed ◄───────────┘ (refunded)
 *
 * Every transition takes a row lock, is checked against the table below, and writes an append-only
 * history row. Moving to `paid` additionally requires a verified payment (or a zero total), checked
 * here so no caller can skip it. A held order still records payments, but fulfilment waits for staff.
 */
final class OrderStateMachine
{
    /** @var array<string, list<string>> */
    public const TRANSITIONS = [
        'pending' => ['awaiting_payment', 'paid', 'cancelled'],
        'awaiting_payment' => ['paid', 'cancelled'],
        'paid' => ['processing', 'refunded'],
        'processing' => ['provisioning', 'active', 'failed', 'refunded'],
        'provisioning' => ['active', 'failed', 'refunded'],
        'failed' => ['provisioning', 'cancelled', 'refunded'],
        'active' => ['refunded'],
        'cancelled' => [],
        'refunded' => [],
    ];

    public const STATUSES = ['pending', 'awaiting_payment', 'paid', 'processing', 'provisioning', 'active', 'failed', 'cancelled', 'refunded'];

    /** Customer-facing wording. */
    public const LABELS = [
        'pending' => 'Pending', 'awaiting_payment' => 'Awaiting payment', 'paid' => 'Paid', 'processing' => 'Processing',
        'provisioning' => 'Provisioning', 'active' => 'Active', 'failed' => 'Needs attention', 'cancelled' => 'Cancelled', 'refunded' => 'Refunded',
    ];

    public static function can(string $from, string $to): bool
    {
        return in_array($to, self::TRANSITIONS[$from] ?? [], true);
    }

    /**
     * @param  bool  $manual  true when staff act deliberately (holds do not block them)
     */
    public function transition(Order $order, string $to, ?Authenticatable $actor = null, ?string $reason = null, bool $manual = false): Order
    {
        return DB::transaction(function () use ($order, $to, $actor, $reason, $manual) {
            /** @var Order $locked */
            $locked = Order::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            $from = $locked->status;
            if ($from === $to) {
                return $locked; // idempotent: a repeated signal changes nothing
            }
            if (! self::can($from, $to)) {
                throw ApiException::make('order.invalid_transition', 'An order that is '.strtolower(self::LABELS[$from]).' cannot become '.strtolower(self::LABELS[$to]).'.', 409, ['from' => $from, 'to' => $to]);
            }
            // A hold pauses fulfilment; it never stops a payment from being recorded or an order being cancelled.
            if ($locked->held_at && ! $manual && ! in_array($to, ['cancelled', 'paid'], true)) {
                throw ApiException::make('order.on_hold', 'This order is on hold. A member of staff must release it first.', 409);
            }
            if ($to === 'paid' && ! $this->settled($locked)) {
                throw ApiException::make('order.not_paid', 'The order has no verified payment covering its total.', 409);
            }

            $stamps = match ($to) {
                'paid' => ['paid_at' => now()],
                'active' => ['activated_at' => now()],
                'cancelled' => ['cancelled_at' => now(), 'cancel_reason' => $reason],
                default => [],
            };
            $locked->forceFill(['status' => $to] + $stamps)->save();

            OrderStatusHistory::query()->create([
                'order_id' => $locked->id, 'from_status' => $from, 'to_status' => $to,
                'actor_type' => $actor instanceof Model ? $actor->getMorphClass() : null,
                'actor_id' => $actor instanceof Model ? $actor->getKey() : null,
                'reason' => $reason,
            ]);
            OutboxEvent::query()->create([
                'type' => 'order.'.$to, 'aggregate_type' => 'orders', 'aggregate_id' => $locked->id,
                'payload' => ['order_id' => $locked->id, 'number' => $locked->number, 'from' => $from, 'to' => $to], 'available_at' => now(), 'attempts' => 0,
            ]);

            return $locked;
        });
    }

    /** Append a timeline entry. */
    public static function event(Order|string $order, string $type, string $message, array $data = [], bool $internal = false, ?Authenticatable $actor = null): OrderEvent
    {
        return OrderEvent::query()->create([
            'order_id' => $order instanceof Order ? $order->id : $order, 'type' => $type, 'message' => $message,
            'data' => $data ?: null, 'internal' => $internal,
            'actor_type' => $actor instanceof Model ? $actor->getMorphClass() : null,
            'actor_id' => $actor instanceof Model ? $actor->getKey() : null,
        ]);
    }

    /** Verified payments allocated to the order's invoice cover its total (or nothing is due). */
    private function settled(Order $order): bool
    {
        $total = BigDecimal::of((string) DB::table('orders')->where('id', $order->id)->value('total'));
        if ($total->isZero()) {
            return true;
        }
        $paid = (string) DB::table('payment_allocations as a')->join('payments as p', 'p.id', '=', 'a.payment_id')
            ->join('invoices as i', 'i.id', '=', 'a.invoice_id')->where('i.order_id', $order->id)
            ->where('p.status', 'succeeded')->whereNotNull('p.verified_at')->where('p.currency', $order->currency)->sum('a.amount');

        return BigDecimal::of($paid === '' ? '0' : $paid)->isGreaterThanOrEqualTo($total);
    }
}

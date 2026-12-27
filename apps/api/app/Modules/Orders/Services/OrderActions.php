<?php

declare(strict_types=1);

namespace App\Modules\Orders\Services;

use App\Core\Exceptions\ApiException;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Services\OrderInvoicer;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Notifications\OrderCancelled;
use App\Modules\Payments\Models\Payment;
use App\Modules\Provisioning\Models\Service;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;

/** Cancelling, holding and annotating orders. Paid orders are never cancelled: they are refunded. */
final class OrderActions
{
    public function __construct(private readonly OrderStateMachine $states, private readonly OrderInvoicer $invoicer) {}

    /** @param  'customer'|'staff'|'system'  $by */
    public function cancel(Order $order, string $reason, ?Authenticatable $actor, string $by): Order
    {
        $cancelled = DB::transaction(function () use ($order, $reason, $actor, $by) {
            /** @var Order $locked */
            $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'cancelled') {
                return $locked;
            }
            $allowed = $by === 'customer' ? ['pending', 'awaiting_payment'] : ['pending', 'awaiting_payment', 'failed'];
            if (! in_array($locked->status, $allowed, true)) {
                throw ApiException::make('order.not_cancellable', $locked->paid_at
                    ? 'This order has been paid. Ask our billing team about a refund instead.'
                    : 'This order can no longer be cancelled.', 409);
            }
            $verified = Payment::query()->where('order_id', $locked->id)->where('status', 'succeeded')->exists();
            if ($verified) {
                throw ApiException::make('order.has_payment', 'This order has a confirmed payment. Refund it instead of cancelling.', 409);
            }
            if ($by === 'customer' && Payment::query()->where('order_id', $locked->id)->where('status', 'pending')->whereNotNull('customer_submitted_at')->exists()) {
                throw ApiException::make('order.transfer_reported', 'You reported a bank transfer for this order. Contact our billing team to cancel it.', 409);
            }

            Payment::query()->where('order_id', $locked->id)->whereIn('status', ['initiated', 'pending'])->update(['status' => 'cancelled', 'failure_reason' => 'Order cancelled.', 'updated_at' => now()]);
            foreach (Invoice::query()->where('order_id', $locked->id)->get() as $invoice) {
                $this->invoicer->void($invoice);
            }
            $locked->couponRedemptions()->delete(); // the code can be used again
            foreach ($locked->items()->get() as $item) {
                foreach ($item->services()->whereIn('services.status', ['pending', 'provisioning', 'failed'])->get() as $service) {
                    /** @var Service $service */
                    $service->forceFill(['status' => 'cancelled'])->save();
                }
                if ($item->status !== 'active') {
                    $item->forceFill(['status' => 'cancelled'])->save();
                }
            }
            $this->states->transition($locked, 'cancelled', $actor, $reason, manual: $by === 'staff');

            return $locked->refresh();
        });
        DB::afterCommit(fn () => $cancelled->placedBy()->first()?->notify(new OrderCancelled($cancelled, $reason)));

        return $cancelled;
    }

    public function hold(Order $order, string $reason, StaffUser $staff): Order
    {
        return DB::transaction(function () use ($order, $reason, $staff) {
            $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if (in_array($locked->status, ['active', 'cancelled', 'refunded'], true)) {
                throw ApiException::make('order.not_holdable', 'Only open orders can be put on hold.', 409);
            }
            $locked->forceFill(['held_at' => now(), 'hold_reason' => $reason, 'held_by' => $staff->id])->save();
            OrderStateMachine::event($locked, 'order.held', 'Put on hold: '.$reason, internal: true, actor: $staff);
            OrderStateMachine::event($locked, 'order.reviewing', 'Our team is reviewing this order.');

            return $locked;
        });
    }

    /** @return array{order: Order, resume: bool} resume = a paid order should continue to fulfilment */
    public function release(Order $order, StaffUser $staff, ?string $note): array
    {
        return DB::transaction(function () use ($order, $staff, $note) {
            $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if (! $locked->held_at) {
                throw ApiException::make('order.not_held', 'This order is not on hold.', 409);
            }
            $locked->forceFill(['held_at' => null, 'hold_reason' => null, 'held_by' => null])->save();
            OrderStateMachine::event($locked, 'order.released', 'Hold released'.($note ? ': '.$note : '.'), internal: true, actor: $staff);

            return ['order' => $locked, 'resume' => $locked->status === 'paid'];
        });
    }

    public function note(Order $order, string $text, StaffUser $staff, bool $customerVisible): void
    {
        OrderStateMachine::event($order, 'note', $text, internal: ! $customerVisible, actor: $staff);
    }
}

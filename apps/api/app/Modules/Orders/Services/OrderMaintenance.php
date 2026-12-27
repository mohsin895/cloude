<?php

declare(strict_types=1);

namespace App\Modules\Orders\Services;

use App\Modules\Identity\Models\User;
use App\Modules\Orders\Models\Cart;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Notifications\CartReminder;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\PaymentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Scheduled housekeeping.
 *
 *  expireUnpaid()   cancel orders whose payment window passed (invoice voided, coupon and capacity
 *                   released). Before cancelling, open provider payments are checked once more so a
 *                   payment made at the last minute is not lost. Reported bank transfers wait for staff.
 *  sweepCarts()     one reminder for idle carts of signed-in customers who opted in to marketing email;
 *                   expired carts are marked abandoned (guest carts are deleted).
 */
final class OrderMaintenance
{
    public function __construct(private readonly OrderActions $actions, private readonly PaymentService $payments) {}

    /** @return array{cancelled:int, waiting:int} */
    public function expireUnpaid(): array
    {
        $cancelled = 0;
        $waiting = 0;
        $due = Order::query()->whereIn('status', ['pending', 'awaiting_payment'])->whereNotNull('payment_due_at')->where('payment_due_at', '<', now())->whereNull('held_at')->limit(500)->get();
        foreach ($due as $order) {
            try {
                foreach (Payment::query()->where('order_id', $order->id)->whereIn('status', ['initiated', 'pending'])->whereNotIn('method', ['bank_transfer', 'wallet'])->get() as $p) {
                    $this->payments->checkReturn($p, []);
                }
                $order->refresh();
                if (! in_array($order->status, ['pending', 'awaiting_payment'], true)) {
                    continue;
                }
                $reported = Payment::query()->where('order_id', $order->id)->where('status', 'pending')->whereNotNull('customer_submitted_at')->exists();
                if ($reported) {
                    $waiting++;
                    if (! $order->events()->where('type', 'payment.overdue_review')->exists()) {
                        OrderStateMachine::event($order, 'payment.overdue_review', 'Payment window passed while a reported bank transfer is waiting for verification.', internal: true);
                    }

                    continue;
                }
                $this->actions->cancel($order, 'Not paid within the payment window.', null, 'system');
                $cancelled++;
            } catch (Throwable $e) {
                Log::warning('orders.expire_failed', ['order' => $order->id, 'error' => $e->getMessage()]);
            }
        }

        return ['cancelled' => $cancelled, 'waiting' => $waiting];
    }

    /** @return array{reminded:int, abandoned:int, deleted:int} */
    public function sweepCarts(): array
    {
        $reminded = 0;
        if (config('nelsis.orders.cart_reminders')) {
            $idle = Cart::query()->where('status', 'active')->whereNotNull('user_id')->whereNull('reminded_at')
                ->where('last_activity_at', '<', now()->subHours((int) config('nelsis.orders.cart_reminder_after_hours', 24)))
                ->where('expires_at', '>', now())->whereHas('items')
                ->whereExists(fn ($q) => $q->from('customer_profiles')->whereColumn('customer_profiles.user_id', 'carts.user_id')->where('customer_profiles.marketing_consent', true))
                ->limit(500)->get();
            foreach ($idle as $cart) {
                $claimed = Cart::query()->whereKey($cart->id)->whereNull('reminded_at')->update(['reminded_at' => now()]);
                if ($claimed && ($user = User::query()->find($cart->user_id))) {
                    $user->notify(new CartReminder($cart->items()->count()));
                    $reminded++;
                }
            }
        }

        $expired = Cart::query()->where('status', 'active')->where('expires_at', '<', now());
        $deleted = (clone $expired)->whereNull('user_id')->delete();
        $abandoned = (clone $expired)->whereNotNull('user_id')->update(['status' => 'abandoned', 'updated_at' => now()]);
        DB::table('carts')->where('status', 'abandoned')->where('updated_at', '<', now()->subDays(90))->delete();

        return ['reminded' => $reminded, 'abandoned' => $abandoned, 'deleted' => $deleted];
    }
}

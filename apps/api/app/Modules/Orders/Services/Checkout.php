<?php

declare(strict_types=1);

namespace App\Modules\Orders\Services;

use App\Core\Exceptions\ApiException;
use App\Core\Support\Money\MoneyMath;
use App\Modules\Billing\Services\OrderInvoicer;
use App\Modules\Companies\Models\Organization;
use App\Modules\Identity\Models\User;
use App\Modules\Orders\Jobs\StartFulfilment;
use App\Modules\Orders\Models\Cart;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderStatusHistory;
use App\Modules\Orders\Notifications\OrderPlaced;
use App\Modules\Payments\Models\PaymentGateway;
use App\Modules\Payments\Services\GatewayRegistry;
use App\Modules\Pricing\Services\PriceBook;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Turns the customer's cart into an order and its invoice, atomically.
 *
 * Guards, in order: the cart is locked (two tabs submitting at once get the same order back); the
 * whole cart is re-priced inside a capacity lock; anything that stops an item being ordered aborts;
 * the total must equal what the customer reviewed (expected_total_minor), otherwise the new figures
 * are returned for review; the payment method must be enabled for the currency; promotion limits are
 * re-checked under a lock on the promotion. The HTTP layer adds Idempotency-Key replay on top.
 */
final class Checkout
{
    public function __construct(
        private readonly CartService $carts,
        private readonly OrderInvoicer $invoicer,
        private readonly OrderStateMachine $states,
        private readonly PriceBook $prices,
        private readonly GatewayRegistry $gateways,
    ) {}

    /**
     * @param  array{contact:array{name:string, email:string, phone?:?string}, company?:?array{name:string, tax_id?:?string},
     *               billing_address:array{line1:string, line2?:?string, city:string, region?:?string, postal_code?:?string, country:string},
     *               payment_method:?string, expected_total_minor:int, save_address?:bool, idempotency_key:string, ip?:?string, user_agent?:?string}  $in
     * @return array{order: Order, duplicate: bool}
     */
    public function place(User $user, Organization $org, Cart $cart, array $in): array
    {
        OrderInvoicer::entity(); // fail early and clearly when billing is not set up

        $result = DB::transaction(function () use ($user, $org, $cart, $in) {
            /** @var Cart $locked */
            $locked = Cart::query()->whereKey($cart->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'converted') {
                $existing = Order::query()->where('cart_id', $locked->id)->latest()->first();
                if ($existing) {
                    return ['order' => $existing, 'duplicate' => true];
                }
            }
            if ($locked->status !== 'active') {
                throw ApiException::make('cart.expired', 'This cart has expired. Add the items again.', 410);
            }
            DB::statement('SELECT pg_advisory_xact_lock(hashtext(?))', ['nelsis:checkout:capacity']);

            $country = strtoupper($in['billing_address']['country']);
            $locked->forceFill(['country' => $country, 'organization_id' => $org->id])->save();
            $priced = $this->carts->price($locked, $org->id);
            if ($priced['count'] === 0) {
                throw ApiException::make('checkout.cart_empty', 'Your cart is empty.', 422);
            }
            if (! $priced['checkout_ready']) {
                throw ApiException::make('checkout.cart_invalid', $priced['issues'][0] ?? 'Something in your cart cannot be ordered.', 422, ['issues' => $priced['issues']]);
            }
            $total = (int) $priced['totals']['due_today_minor'];
            if ($total !== (int) $in['expected_total_minor']) {
                throw ApiException::make('checkout.price_changed', 'The total has changed since you reviewed your order. Check the new total and place the order again.', 409,
                    ['totals' => $priced['totals'], 'currency' => $priced['currency']]);
            }
            $gateway = $total > 0 ? $this->gateway($in['payment_method'] ?? null, $locked->currency) : null;

            $couponId = null;
            if ($priced['coupon']['applied'] ?? false) {
                $coupon = DB::table('coupons')->whereRaw('upper(code) = ?', [$locked->coupon_code])->lockForUpdate()->first();
                $couponId = $coupon?->id;
            }

            $tax = array_sum(array_map(fn ($i) => (int) ($i['totals']['tax_minor'] ?? 0), $priced['items']));
            $discount = (int) $priced['totals']['discount_minor'];
            $cur = $locked->currency;
            $money = fn (int $minor) => MoneyMath::toDecimalString(MoneyMath::fromMinor($minor, $cur));
            $window = $gateway?->payment_window_hours ?: (int) config('nelsis.orders.payment_window_hours', 72);

            $order = Order::query()->create([
                'number' => $this->number(), 'organization_id' => $org->id, 'placed_by' => $user->id, 'status' => 'pending', 'currency' => $cur,
                'subtotal' => $money($total - $tax + $discount), 'discount_total' => $money($discount), 'tax_total' => $money($tax), 'total' => $money($total),
                'renewal_total' => $money((int) $priced['totals']['renewal_minor']),
                'coupon_id' => $couponId, 'coupon_code' => $couponId ? $locked->coupon_code : null,
                'idempotency_key' => hash('sha256', $user->id.'|'.$in['idempotency_key']),
                'ip' => $in['ip'] ?? null, 'user_agent' => isset($in['user_agent']) ? Str::limit($in['user_agent'], 490, '') : null,
                'placed_at' => now(), 'cart_id' => $locked->id, 'country' => $country,
                'contact' => array_filter($in['contact'], fn ($v) => $v !== null && $v !== ''),
                'company' => isset($in['company']['name']) && $in['company']['name'] !== '' ? array_filter($in['company'], fn ($v) => $v !== null && $v !== '') : null,
                'billing_address' => array_filter($in['billing_address'], fn ($v) => $v !== null && $v !== '') + ['country' => $country],
                'payment_method' => $gateway?->code, 'terms_version' => (string) config('nelsis.legal.terms_version'), 'terms_accepted_at' => now(),
                'payment_due_at' => $total > 0 ? now()->addHours($window) : null,
                'tracking' => isset($in['tracking']) ? array_filter($in['tracking'], fn ($v) => $v !== null && $v !== '') : null,
            ]);

            foreach ($priced['items'] as $item) {
                $t = $item['totals'];
                $quantity = (int) $item['quantity'];
                $planLine = collect($item['lines'])->firstWhere('kind', 'plan') ?? $item['lines'][0];
                $locationId = $item['location'] ? DB::table('locations')->where('code', $item['location']['code'])->value('id') : null;
                $order->items()->create([
                    'kind' => $item['kind'], 'plan_id' => $item['plan']['id'] ?? null, 'cycle' => $item['cycle'], 'years' => $item['years'], 'domain' => $item['domain'],
                    'location_id' => $locationId, 'config' => $item['config'] ?: null, 'quantity' => $quantity, 'currency' => $cur,
                    'plan_price_id' => $item['plan'] ? $this->prices->planPrice($item['plan']['id'], (string) $item['cycle'], $cur, $this->prices->regionForCountry($country)?->id)?->id : null,
                    'description' => $item['domain'] && $item['kind'] === 'service' ? "{$item['title']} ({$item['domain']})" : ($planLine['label'] ?? $item['title']),
                    'unit_amount' => $money(intdiv((int) $planLine['recurring_minor'], max(1, $quantity))),
                    'setup_fee' => $money((int) $t['setup_minor']), 'discount' => $money((int) $t['discount_minor']), 'tax' => $money((int) $t['tax_minor']),
                    'total' => $money((int) $t['due_today_minor']), 'renewal_amount' => $money((int) $t['renewal_minor']),
                    'lines' => array_merge(
                        array_map(fn ($l) => $l + ['tax_rate_percent' => $item['taxes'][0]['rate_percent'] ?? '0'], $item['lines']),
                        array_map(fn ($d) => ['kind' => 'discount', 'label' => $d['name'], 'amount_minor' => -1 * (int) $d['amount_minor']], $item['discounts']),
                        array_map(fn ($x) => ['kind' => 'tax', 'label' => $x['name'].' '.$x['rate_percent'].'%'.($x['inclusive'] ? ' (included)' : ''), 'amount_minor' => (int) $x['amount_minor']], $item['taxes']),
                    ),
                ]);
            }
            if ($couponId) {
                $order->couponRedemptions()->create(['coupon_id' => $couponId, 'organization_id' => $org->id, 'currency' => $cur, 'amount' => $money($discount)]);
            }
            OrderStatusHistory::query()->create(['order_id' => $order->id, 'from_status' => null, 'to_status' => 'pending', 'actor_type' => $user->getMorphClass(), 'actor_id' => $user->id, 'reason' => 'Order placed']);
            OrderStateMachine::event($order, 'order.placed', 'Order placed. Terms of Service version '.$order->terms_version.' accepted.', ['items' => count($priced['items'])], actor: $user);

            $this->saveDetails($org, $in);
            $this->invoicer->issue($order);
            $locked->forceFill(['status' => 'converted'])->save();

            if ($total === 0) {
                $this->states->transition($order, 'paid', $user, 'Nothing to pay');
                OrderStateMachine::event($order, 'payment.not_required', 'Nothing to pay for this order.');
                DB::afterCommit(fn () => StartFulfilment::dispatch($order->id));
            }

            return ['order' => $order->refresh(), 'duplicate' => false];
        });

        if (! $result['duplicate']) {
            DB::afterCommit(fn () => $user->notify(new OrderPlaced($result['order'])));
        }

        return $result;
    }

    private function gateway(?string $code, string $currency): PaymentGateway
    {
        $gateway = $code ? $this->gateways->available($currency)->firstWhere('code', $code) : null;

        return $gateway ?? throw ApiException::make('checkout.payment_method', 'Choose a payment method that accepts '.$currency.'.', 422);
    }

    private function saveDetails(Organization $org, array $in): void
    {
        $company = $in['company'] ?? null;
        $updates = [];
        if (! empty($company['name']) && ! $org->legal_name) {
            $updates['legal_name'] = $company['name'];
        }
        if (! empty($company['tax_id']) && ! $org->tax_id) {
            $updates['tax_id'] = $company['tax_id'];
        }
        if (! $org->country_code) {
            $updates['country_code'] = strtoupper($in['billing_address']['country']);
        }
        if ($updates) {
            $org->forceFill($updates)->save();
        }
        if ($in['save_address'] ?? false) {
            $a = $in['billing_address'];
            $org->addresses()->where('type', 'billing')->update(['is_default' => false]);
            $org->addresses()->create(['type' => 'billing', 'line1' => $a['line1'], 'line2' => $a['line2'] ?? null, 'city' => $a['city'], 'region' => $a['region'] ?? null,
                'postal_code' => $a['postal_code'] ?? null, 'country_code' => strtoupper($a['country']), 'is_default' => true]);
        }
    }

    private function number(): string
    {
        do {
            $number = 'ORD-'.now()->format('ymd').'-'.strtoupper(substr(str_replace(['0', 'O', 'I', 'L', '1'], '', (string) Str::ulid()), -5));
        } while (Order::query()->where('number', $number)->exists());

        return $number;
    }
}

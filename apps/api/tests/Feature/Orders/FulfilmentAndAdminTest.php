<?php

declare(strict_types=1);

use App\Core\Exceptions\ApiException;
use App\Modules\Orders\Models\Cart;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Notifications\CartReminder;
use App\Modules\Orders\Notifications\OrderCancelled;
use App\Modules\Orders\Notifications\ServicesActive;
use App\Modules\Orders\Services\OrderMaintenance;
use App\Modules\Orders\Services\OrderStateMachine;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\SandboxPaymentSession;
use Database\Seeders\DemoContentSeeder;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

beforeEach(function () {
    Notification::fake();
    $this->seed(DemoContentSeeder::class);
    config(['nelsis.portal_url' => 'http://localhost:3000']);
    foreach (['auth', 'cart', 'checkout', 'payments'] as $limiter) {
        RateLimiter::for($limiter, fn () => Limit::none());
    }
    $this->c = ordCustomer();
});

/** Place and pay an order through the sandbox. */
function paidOrder(array $c, array $items = []): string
{
    $id = ordPlace($c, $items)->assertCreated()->json('data.id');
    ordSandbox(ordPay($c, $id)->json('data.next.url'), 'approve')->assertOk();

    return $id;
}

it('only allows transitions from the order state machine', function () {
    expect(OrderStateMachine::can('pending', 'paid'))->toBeTrue()
        ->and(OrderStateMachine::can('awaiting_payment', 'active'))->toBeFalse()
        ->and(OrderStateMachine::can('cancelled', 'awaiting_payment'))->toBeFalse()
        ->and(OrderStateMachine::can('active', 'cancelled'))->toBeFalse()
        ->and(OrderStateMachine::can('failed', 'provisioning'))->toBeTrue();

    $order = Order::query()->findOrFail(ordPlace($this->c)->json('data.id'));
    $sm = app(OrderStateMachine::class);
    expect(fn () => $sm->transition($order, 'active'))->toThrow(ApiException::class, 'cannot become active');
    expect(fn () => $sm->transition($order, 'paid'))->toThrow(ApiException::class, 'no verified payment');
    expect(fn () => DB::table('orders')->where('id', $order->id)->update(['status' => 'paid']))->toThrow(QueryException::class); // paid needs paid_at
    expect(fn () => DB::table('order_status_history')->where('order_id', $order->id)->delete())->toThrow(QueryException::class);
});

it('provisions manually: staff complete each item, services and subscriptions go live, the order becomes active', function () {
    $id = paidOrder($this->c, [ordVps(['quantity' => 2]), ['kind' => 'domain_register', 'domain' => 'rahman-live.com', 'years' => 1]]);
    $order = $this->getJson(api("organizations/{$this->c['org']->id}/orders/{$id}"), ordH($this->c))->assertOk()->json('data');
    $order['items'] = collect($order['items'])->sortBy('kind', descending: true)->values()->all(); // service first
    expect($order['status'])->toBe('provisioning')->and($order['items'][0]['services'])->toHaveCount(2)
        ->and(collect($order['timeline'])->pluck('message')->implode(' | '))->toContain('our team is setting this up')
        ->and(DB::table('domains')->where('fqdn', 'rahman-live.com')->value('status'))->toBe('pending_registration');

    $ops = ordStaff('support'); // support has services.manage
    $vps = $order['items'][0]['id'];
    $domain = $order['items'][1]['id'];
    $this->postJson(api("staff/orders/{$id}/items/{$vps}/complete"), ['provider_ref' => 'vm-1001'], $ops['h'])->assertStatus(422)->assertJsonValidationErrors(['confirm']);
    $this->postJson(api("staff/orders/{$id}/items/{$vps}/complete"), ['provider_ref' => 'vm-1001', 'confirm' => true, 'note' => 'Created in Proxmox'], $ops['h'])
        ->assertOk()->assertJsonPath('data.status', 'provisioning');
    expect(DB::table('services')->where('organization_id', $this->c['org']->id)->where('status', 'active')->count())->toBe(2)
        ->and(DB::table('subscriptions')->where('organization_id', $this->c['org']->id)->count())->toBe(2)
        ->and((string) DB::table('subscriptions')->where('organization_id', $this->c['org']->id)->value('amount'))->toBe('1667.5000');

    $this->postJson(api("staff/orders/{$id}/items/{$domain}/complete"), ['registrar_ref' => 'REG-55', 'expires_at' => now()->addYear()->toDateString(), 'confirm' => true], ordStaff('support')['h'])
        ->assertOk()->assertJsonPath('data.status', 'active');
    expect(DB::table('domains')->where('fqdn', 'rahman-live.com')->value('status'))->toBe('active');
    Notification::assertSentTo($this->c['user'], ServicesActive::class);

    // Internal notes stay internal.
    $customerView = collect($this->getJson(api("organizations/{$this->c['org']->id}/orders/{$id}"), ordH($this->c))->json('data.timeline'))->pluck('message')->implode(' ');
    expect($customerView)->not->toContain('Proxmox');
});

it('marks failed provisioning, alerts, and recovers on retry', function () {
    $id = paidOrder($this->c);
    $item = Order::query()->findOrFail($id)->items()->value('id');
    $ops = ordStaff('support');
    $this->postJson(api("staff/orders/{$id}/items/{$item}/fail"), ['reason' => 'Hypervisor out of disk'], $ops['h'])->assertOk()->assertJsonPath('data.status', 'failed');
    expect(DB::table('services')->where('organization_id', $this->c['org']->id)->value('status'))->toBe('failed');
    $customer = $this->getJson(api("organizations/{$this->c['org']->id}/orders/{$id}"), ordH($this->c))->json('data');
    expect($customer['status_label'])->toBe('Needs attention')->and(collect($customer['timeline'])->pluck('message')->implode(' '))->not->toContain('Hypervisor');

    $this->postJson(api("staff/orders/{$id}/items/{$item}/retry"), [], ordStaff('support')['h'])->assertOk()->assertJsonPath('data.status', 'provisioning');
    expect(DB::table('provisioning_jobs')->where('action', 'create')->count())->toBe(2);
    $this->postJson(api("staff/orders/{$id}/items/{$item}/complete"), ['confirm' => true], ordStaff('support')['h'])->assertOk()->assertJsonPath('data.status', 'active');
    $this->postJson(api("staff/orders/{$id}/items/{$item}/retry"), [], ordStaff('support')['h'])->assertStatus(409);
});

it('pauses fulfilment while an order is on hold but still records the payment', function () {
    $id = ordPlace($this->c)->json('data.id');
    $start = ordPay($this->c, $id)->json('data');
    $billing = ordStaff('billing');
    $this->postJson(api("staff/orders/{$id}/hold"), ['reason' => 'Unusual order, checking identity'], $billing['h'])->assertOk()->assertJsonPath('data.hold.reason', 'Unusual order, checking identity');

    SandboxPaymentSession::query()->whereKey(basename($start['next']['url']))->update(['status' => 'approved', 'txn_id' => 'SBX-HOLD00000001']);
    ordCheck($this->c, $id, $start['payment']['id'])->assertJsonPath('data.payment.status', 'succeeded');
    expect(Order::query()->find($id)->status)->toBe('paid')->and(DB::table('services')->count())->toBe(0);

    $this->postJson(api("staff/orders/{$id}/release"), ['note' => 'Identity confirmed'], ordStaff('billing')['h'])->assertOk();
    expect(Order::query()->find($id)->status)->toBe('provisioning');
});

it('requires two people for a refund and refunds the whole order', function () {
    $id = paidOrder($this->c);
    $payment = Payment::query()->where('order_id', $id)->where('status', 'succeeded')->firstOrFail();
    $requester = ordStaff('support');
    $this->postJson(api("staff/orders/{$id}/refunds"), ['payment_id' => $payment->id, 'amount_minor' => 999999, 'reason' => 'Customer changed mind', 'destination' => 'original_method'], $requester['h'])
        ->assertStatus(422)->assertJsonPath('code', 'refund.amount');
    $refund = $this->postJson(api("staff/orders/{$id}/refunds"), ['payment_id' => $payment->id, 'amount_minor' => 166750, 'reason' => 'Customer changed mind', 'destination' => 'original_method'], ordStaff('support')['h'])
        ->assertOk()->json('data.refunds.0.id');

    // Support cannot approve; a billing user can, but not their own request.
    $this->postJson(api("staff/orders/{$id}/refunds/{$refund}/decision"), ['decision' => 'approve'], ordStaff('support')['h'])->assertForbidden();
    $self = $this->postJson(api("staff/orders/{$id}/refunds"), ['payment_id' => $payment->id, 'amount_minor' => 1, 'reason' => 'Self approval test', 'destination' => 'wallet'], ($b = ordStaff('billing'))['h'])
        ->assertStatus(422); // nothing left: the first request already reserves the full amount
    $approver = ordStaff('billing');
    $this->postJson(api("staff/orders/{$id}/refunds/{$refund}/decision"), ['decision' => 'approve', 'note' => 'OK per policy'], $approver['h'])->assertOk()->assertJsonPath('data.refunds.0.status', 'approved');
    expect(Order::query()->find($id)->status)->toBe('provisioning'); // nothing has been sent yet

    $this->postJson(api("staff/orders/{$id}/refunds/{$refund}/sent"), ['reference' => 'SSL-REF-1', 'confirm' => true], ordStaff('billing')['h'])->assertOk()->assertJsonPath('data.status', 'refunded');
    expect(Payment::query()->find($payment->id)->status)->toBe('refunded')
        ->and(DB::table('services')->where('organization_id', $this->c['org']->id)->value('status'))->toBe('cancelled')
        ->and(DB::table('ledger_transactions')->where('type', 'refund.paid')->count())->toBe(1);
});

it('blocks self-approval of refunds', function () {
    $id = paidOrder($this->c);
    $payment = Payment::query()->where('order_id', $id)->where('status', 'succeeded')->firstOrFail();
    $billing = ordStaff('billing');
    $refund = $this->postJson(api("staff/orders/{$id}/refunds"), ['payment_id' => $payment->id, 'amount_minor' => 50000, 'reason' => 'Partial goodwill credit', 'destination' => 'wallet'], $billing['h'])->json('data.refunds.0.id');
    $this->postJson(api("staff/orders/{$id}/refunds/{$refund}/decision"), ['decision' => 'approve'], $this->bearer(test()->staffToken($billing['staff'])))->assertForbidden()->assertJsonPath('code', 'refund.four_eyes');
    $this->postJson(api("staff/orders/{$id}/refunds/{$refund}/decision"), ['decision' => 'approve'], ordStaff('billing')['h'])->assertOk();
    expect((string) DB::table('wallets')->where('organization_id', $this->c['org']->id)->value('balance'))->toBe('500.0000')
        ->and(Payment::query()->find($payment->id)->status)->toBe('partially_refunded')
        ->and(Order::query()->find($id)->status)->toBe('provisioning');
});

it('lets customers cancel unpaid orders and staff search the queue', function () {
    $id = ordPlace($this->c, [], ['payment_method' => 'sandbox'])->json('data.id');
    $this->postJson(api("organizations/{$this->c['org']->id}/orders/{$id}/cancel"), [], ordH($this->c))->assertOk()->assertJsonPath('data.status', 'cancelled');
    expect(DB::table('invoices')->where('order_id', $id)->value('status'))->toBe('void')
        ->and(DB::table('ledger_transactions')->where('type', 'invoice.issued.reversal')->count())->toBe(1);
    Notification::assertSentTo($this->c['user'], OrderCancelled::class);

    $paid = paidOrder($this->c);
    $this->postJson(api("organizations/{$this->c['org']->id}/orders/{$paid}/cancel"), [], ordH($this->c))->assertStatus(409)->assertJsonPath('code', 'order.not_cancellable');
    $this->postJson(api("staff/orders/{$paid}/cancel"), ['reason' => 'Trying to cancel a paid order'], ordStaff('billing')['h'])->assertStatus(409);

    $viewer = ordStaff('read-only');
    $number = Order::query()->find($paid)->number;
    $this->getJson(api('staff/orders?q='.$number), $viewer['h'])->assertOk()->assertJsonPath('data.0.id', $paid);
    $this->getJson(api('staff/orders?queue=provisioning'), ordStaff('read-only')['h'])->assertOk()->assertJsonCount(1, 'data');
    $this->getJson(api('staff/orders/overview'), ordStaff('read-only')['h'])->assertOk()->assertJsonPath('data.needs_action.manual_provisioning', 1);
    $this->postJson(api("staff/orders/{$paid}/hold"), ['reason' => 'Read-only cannot do this'], ordStaff('read-only')['h'])->assertForbidden();
    $this->getJson(api('staff/orders'), $this->bearer($this->c['token']))->assertForbidden();
});

it('expires unpaid orders, releasing capacity and the promotion, but rescues late payments and reported transfers', function () {
    $sin = DB::table('locations')->where('code', 'sin')->value('id');
    DB::table('capacity_pools')->where(['location_id' => $sin, 'resource' => 'vcpu'])->update(['total_units' => 18, 'reserved_units' => 16]);
    $expired = ordPlace($this->c)->json('data.id');

    $late = ordCustomer();
    DB::table('capacity_pools')->update(['total_units' => 100000]);
    $lateId = ordPlace($late)->json('data.id');
    $start = ordPay($late, $lateId)->json('data');
    SandboxPaymentSession::query()->whereKey(basename($start['next']['url']))->update(['status' => 'approved', 'txn_id' => 'SBX-LATE00000001']); // paid, no notification arrived

    $transfer = ordCustomer();
    $transferId = ordPlace($transfer)->json('data.id');
    $bank = ordPay($transfer, $transferId, 'bank-transfer')->json('data');
    $this->postJson(api("organizations/{$transfer['org']->id}/orders/{$transferId}/payments/{$bank['payment']['id']}/bank-transfer"), ['reference' => 'TT-9'], ordH($transfer))->assertOk();

    Order::query()->whereKey([$expired, $lateId, $transferId])->update(['payment_due_at' => now()->subHour()]);
    $result = app(OrderMaintenance::class)->expireUnpaid();
    expect($result)->toBe(['cancelled' => 1, 'waiting' => 1])
        ->and(Order::query()->find($expired)->status)->toBe('cancelled')
        ->and(Order::query()->find($lateId)->status)->toBe('provisioning')
        ->and(Order::query()->find($transferId)->status)->toBe('awaiting_payment');

    // The capacity the expired order held is free again.
    DB::table('capacity_pools')->where(['location_id' => $sin, 'resource' => 'vcpu'])->update(['total_units' => 16 + 6, 'reserved_units' => 16]); // late order's service and the transfer order hold 2 each
    $this->postJson(api('cart/items'), ordVps(), ordH(ordCustomer()))->assertCreated();
});

it('sends one idle-cart reminder to opted-in customers and expires old carts', function () {
    $opted = ordCustomer();
    DB::table('customer_profiles')->updateOrInsert(['user_id' => $opted['user']->id], ['id' => strtolower((string) Str::ulid()), 'marketing_consent' => true, 'created_at' => now(), 'updated_at' => now()]);
    $this->postJson(api('cart/items'), ordVps(), ordH($opted))->assertCreated();
    $quiet = ordCustomer();
    $this->postJson(api('cart/items'), ordVps(), ordH($quiet))->assertCreated();
    $guest = $this->postJson(api('cart/items'), ordVps(), ordGuest())->json('meta.cart_token');

    Cart::query()->update(['last_activity_at' => now()->subDays(2)]);
    $m = app(OrderMaintenance::class);
    expect($m->sweepCarts()['reminded'])->toBe(1)->and($m->sweepCarts()['reminded'])->toBe(0);
    Notification::assertSentTo($opted['user'], CartReminder::class);
    Notification::assertNotSentTo($quiet['user'], CartReminder::class);

    Cart::query()->update(['expires_at' => now()->subMinute()]);
    expect($m->sweepCarts())->toMatchArray(['abandoned' => 2, 'deleted' => 1]);
    $this->getJson(api('cart'), ordGuest(['X-Cart-Token' => $guest]))->assertJsonPath('data.count', 0);
});

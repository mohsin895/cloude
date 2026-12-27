<?php

declare(strict_types=1);

use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Gateways\SandboxGateway;
use Brick\Math\BigDecimal;
use Database\Seeders\DemoContentSeeder;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;

beforeEach(function () {
    Notification::fake();
    $this->seed(DemoContentSeeder::class);
    config(['nelsis.portal_url' => 'http://localhost:3000']);
    foreach (['auth', 'cart', 'checkout', 'payments'] as $limiter) {
        RateLimiter::for($limiter, fn () => Limit::none());
    }
    $this->c = ordCustomer();
});

function traceStages(array $trace): array
{
    return collect($trace['stages'])->pluck('recorded', 'stage')->all();
}

it('records every stage of one purchase from order to activation, and the money agrees', function () {
    $id = ordPlace($this->c)->assertCreated()->json('data.id');
    $start = ordPay($this->c, $id)->assertOk();
    $paymentId = $start->json('data.payment.id');
    $staff = ordStaff('billing')['h'];

    // Before payment: order exists, nothing after it is claimed.
    $before = $this->getJson(api("staff/orders/{$id}/trace"), $staff)->assertOk()->json('data');
    expect(traceStages($before))->toMatchArray(['order' => true, 'payment' => true, 'verification' => false, 'ledger' => false, 'activation' => false, 'cancellation' => false]);

    ordSandbox($start->json('data.next.url'), 'approve')->assertOk();

    // A delayed duplicate of the same provider notification changes nothing.
    $payload = ['payment_session' => 'dup', 'status' => 'approved'];
    $paid = DB::table('payments')->where('id', $paymentId)->first();
    $counts = fn () => [
        DB::table('payments')->where('order_id', $id)->count(),
        DB::table('payment_allocations')->where('payment_id', $paymentId)->count(),
        DB::table('ledger_transactions')->where('idempotency_key', 'payment.received:'.$paymentId)->count(),
        DB::table('invoices')->where('order_id', $id)->count(),
    ];
    $one = $counts();
    $body = (string) json_encode(['event_id' => 'evt-replay', 'session' => $paid->gateway_txn_id, 'status' => 'approved', 'timestamp' => time()]);
    $this->call('POST', api('payments/notifications/sandbox'), [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_SANDBOX_SIGNATURE' => SandboxGateway::sign($body)], $body);
    $this->call('POST', api('payments/notifications/sandbox'), [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_SANDBOX_SIGNATURE' => SandboxGateway::sign($body)], $body);
    ordCheck($this->c, $id, $paymentId)->assertOk();
    expect($counts())->toBe($one)->and($one)->toBe([1, 1, 1, 1]);

    // Staff completes the manual provisioning; the service goes live with a subscription.
    $item = Order::query()->findOrFail($id)->items()->value('id');
    $this->postJson(api("staff/orders/{$id}/items/{$item}/complete"), ['provider_ref' => 'vm-2001', 'confirm' => true], ordStaff('support')['h'])->assertOk();

    $trace = $this->getJson(api("staff/orders/{$id}/trace"), $staff)->assertOk()->json('data');
    expect(traceStages($trace))->toMatchArray([
        'order' => true, 'payment' => true, 'verification' => true, 'invoice' => true, 'ledger' => true,
        'provisioning' => true, 'activation' => true, 'subscription' => true, 'cancellation' => false,
    ]);
    expect($trace['reconciliation'])->toMatchArray(['payments_equal_allocations' => true, 'allocations_equal_invoice_paid' => true])
        ->and(BigDecimal::of($trace['reconciliation']['confirmed_payments'])->isEqualTo($trace['reconciliation']['invoice_total']))->toBeTrue();
    $sources = collect($trace['timeline'])->pluck('source')->unique()->all();
    expect($sources)->toContain('order', 'payment', 'invoice', 'ledger');

    // The ledger balances for the whole payment.
    $bal = DB::selectOne('select coalesce(sum(debit),0)::text d, coalesce(sum(credit),0)::text c from ledger_entries e join ledger_transactions t on t.id = e.ledger_transaction_id where t.idempotency_key = ?', ['payment.received:'.$paymentId]);
    expect(BigDecimal::of($bal->d)->isEqualTo($bal->c))->toBeTrue()->and(BigDecimal::of($bal->d)->isZero())->toBeFalse();
});

it('records cancellation on its own order', function () {
    $id = ordPlace($this->c)->assertCreated()->json('data.id');
    $this->postJson(api("organizations/{$this->c['org']->id}/orders/{$id}/cancel"), [], ordH($this->c))->assertOk();
    $trace = $this->getJson(api("staff/orders/{$id}/trace"), ordStaff('billing')['h'])->assertOk()->json('data');
    expect(traceStages($trace)['cancellation'])->toBeTrue()->and($trace['order']['status'])->toBe('cancelled');
});

it('keeps the trace for staff only', function () {
    $id = ordPlace($this->c)->assertCreated()->json('data.id');
    $this->getJson(api("staff/orders/{$id}/trace"), ordH($this->c))->assertStatus(403);
    expect($this->getJson(api("staff/orders/{$id}/trace"), ORD_SITE)->status())->toBeIn([401, 403]);
});

it('refuses to delete payments, orders, order items and subscriptions at the database', function () {
    $id = ordPlace($this->c)->assertCreated()->json('data.id');
    $start = ordPay($this->c, $id)->assertOk();
    ordSandbox($start->json('data.next.url'), 'approve')->assertOk();
    $item = Order::query()->findOrFail($id)->items()->value('id');
    $this->postJson(api("staff/orders/{$id}/items/{$item}/complete"), ['confirm' => true], ordStaff('support')['h'])->assertOk();

    foreach (['payments' => 'order_id', 'order_items' => 'order_id', 'orders' => 'id'] as $table => $col) {
        expect(fn () => DB::transaction(fn () => DB::table($table)->where($col, $id)->delete()))->toThrow(QueryException::class, 'financial history');
    }
    expect(fn () => DB::transaction(fn () => DB::table('subscriptions')->where('organization_id', $this->c['org']->id)->delete()))->toThrow(QueryException::class, 'financial history');
    // A parent cannot cascade the delete either.
    expect(fn () => DB::transaction(fn () => DB::table('organizations')->where('id', $this->c['org']->id)->delete()))->toThrow(QueryException::class);
    expect(DB::table('orders')->where('id', $id)->count())->toBe(1);
});

<?php

declare(strict_types=1);

use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Notifications\PaymentFailed;
use App\Modules\Payments\Gateways\SandboxGateway;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentGateway;
use App\Modules\Payments\Models\SandboxPaymentSession;
use App\Modules\Payments\Services\PaymentService;
use Database\Seeders\DemoContentSeeder;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    Notification::fake();
    $this->seed(DemoContentSeeder::class);
    config(['nelsis.portal_url' => 'http://localhost:3000']);
    foreach (['auth', 'cart', 'checkout', 'payments'] as $limiter) {
        RateLimiter::for($limiter, fn () => Limit::none());
    }
    $this->c = ordCustomer();
    $this->order = ordPlace($this->c)->assertCreated()->json('data.id');
});

function sandboxNote(array $data, ?string $signature = null): TestResponse
{
    $body = (string) json_encode($data + ['timestamp' => time()]);

    return test()->call('POST', api('payments/notifications/sandbox'), [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_SANDBOX_SIGNATURE' => $signature ?? SandboxGateway::sign($body)], $body);
}

it('marks an order paid only after the provider confirms, then starts fulfilment', function () {
    $start = ordPay($this->c, $this->order)->assertOk();
    $paymentId = $start->json('data.payment.id');
    expect($start->json('data.next.type'))->toBe('redirect')->and($start->json('data.next.url'))->toContain('/payments/sandbox/')
        ->and(Order::query()->find($this->order)->status)->toBe('awaiting_payment');

    // Coming back with a forged "success" in the query string changes nothing: the provider has no record yet.
    ordCheck($this->c, $this->order, $paymentId, ['status' => 'VALID', 'val_id' => 'forged'])->assertOk()->assertJsonPath('data.payment.status', 'pending');
    expect(Order::query()->find($this->order)->status)->toBe('awaiting_payment');

    // The tester approves on the sandbox page; its signed notification (queue is sync) confirms the payment.
    ordSandbox($start->json('data.next.url'), 'approve')->assertOk()->assertJsonPath('data.status', 'approved');
    $order = Order::query()->findOrFail($this->order);
    $payment = Payment::query()->findOrFail($paymentId);
    expect($payment->status)->toBe('succeeded')->and($payment->verification_method)->toBe('webhook')->and($payment->gateway_txn_id)->toStartWith('SBX-')
        ->and($order->status)->toBe('provisioning')->and($order->paid_at)->not->toBeNull()
        ->and(DB::table('invoices')->where('order_id', $order->id)->value('status'))->toBe('paid')
        ->and(DB::table('ledger_transactions')->where('idempotency_key', 'payment.received:'.$paymentId)->count())->toBe(1)
        ->and(DB::table('services')->where('organization_id', $this->c['org']->id)->value('status'))->toBe('provisioning')
        ->and(DB::table('provisioning_jobs')->where('action', 'create')->value('response'))->toContain('manual');
    expect(DB::table('order_status_history')->where('order_id', $order->id)->orderBy('created_at')->orderBy('id')->pluck('to_status')->all())
        ->toBe(['pending', 'awaiting_payment', 'paid', 'processing', 'provisioning']);

    // The customer's return afterwards is idempotent.
    ordCheck($this->c, $this->order, $paymentId)->assertOk()->assertJsonPath('data.payment.status', 'succeeded');
    expect(DB::table('payment_allocations')->where('payment_id', $paymentId)->count())->toBe(1);
});

it('ignores replayed and forged provider notifications', function () {
    $start = ordPay($this->c, $this->order)->json('data');
    $token = basename($start['next']['url']);
    $ref = $start['payment']['reference'];

    sandboxNote(['event_id' => 'evt-forged', 'reference' => $ref, 'status' => 'approved'], 'bad-signature')->assertStatus(400)->assertJsonPath('code', 'payments.signature_invalid');
    // A correctly signed notification still cannot invent a success: the provider's own record is checked.
    sandboxNote(['event_id' => 'evt-early', 'reference' => $ref, 'status' => 'approved'])->assertOk()->assertJsonPath('data.status', 'pending');
    expect(Order::query()->find($this->order)->status)->toBe('awaiting_payment');

    SandboxPaymentSession::query()->whereKey($token)->update(['status' => 'approved', 'txn_id' => 'SBX-REPLAY000001']);
    sandboxNote(['event_id' => 'evt-1', 'reference' => $ref, 'status' => 'approved'])->assertOk()->assertJsonPath('data.status', 'succeeded');
    sandboxNote(['event_id' => 'evt-1', 'reference' => $ref, 'status' => 'approved'])->assertOk()->assertJsonPath('data.duplicate', true);
    sandboxNote(['event_id' => 'evt-2', 'reference' => $ref, 'status' => 'approved'])->assertOk()->assertJsonPath('data.status', 'succeeded');

    expect(DB::table('payment_allocations')->count())->toBe(1)
        ->and(DB::table('ledger_transactions')->where('type', 'payment.received')->count())->toBe(1)
        ->and(DB::table('gateway_webhook_events')->where('signature_valid', false)->count())->toBe(1);
});

it('keeps the order open after a failed payment and accepts a retry', function () {
    $first = ordPay($this->c, $this->order)->json('data');
    ordSandbox($first['next']['url'], 'decline')->assertOk();
    $failed = Payment::query()->findOrFail($first['payment']['id']);
    expect($failed->status)->toBe('failed')->and($failed->failure_reason)->toBe('The test card was declined.')
        ->and(Order::query()->find($this->order)->status)->toBe('awaiting_payment');
    Notification::assertSentTo($this->c['user'], PaymentFailed::class);

    // Leaving the page without paying cancels that attempt.
    $second = ordPay($this->c, $this->order)->json('data');
    ordSandbox($second['next']['url'], 'cancel')->assertOk();
    ordCheck($this->c, $this->order, $second['payment']['id'])->assertJsonPath('data.payment.status', 'cancelled');

    $third = ordPay($this->c, $this->order)->json('data');
    expect($third['payment']['id'])->not->toBe($second['payment']['id']);
    ordSandbox($third['next']['url'], 'approve');
    expect(Payment::query()->where('order_id', $this->order)->orderBy('attempt')->pluck('status', 'attempt')->all())->toBe([1 => 'failed', 2 => 'cancelled', 3 => 'succeeded'])
        ->and(Order::query()->find($this->order)->status)->toBe('provisioning');

    ordPay($this->c, $this->order)->assertStatus(409)->assertJsonPath('code', 'payments.not_payable');
});

it('replaces an abandoned attempt and still records money if the old one is paid later', function () {
    $old = ordPay($this->c, $this->order)->json('data');
    $new = ordPay($this->c, $this->order)->json('data');
    expect(Payment::query()->find($old['payment']['id'])->status)->toBe('cancelled');

    ordSandbox($new['next']['url'], 'approve');
    // The customer also completes the old page in another tab: the money is kept and credited, not lost.
    ordSandbox($old['next']['url'], 'approve');
    $late = Payment::query()->findOrFail($old['payment']['id']);
    expect($late->status)->toBe('succeeded')->and($late->needs_review)->toBeTrue()
        ->and((string) DB::table('wallets')->where('organization_id', $this->c['org']->id)->value('balance'))->toBe('1667.5000');
});

it('holds a payment for review when the amount does not match', function () {
    $start = ordPay($this->c, $this->order)->json('data');
    SandboxPaymentSession::query()->whereKey(basename($start['next']['url']))->update(['amount' => '100.0000']);
    ordSandbox($start['next']['url'], 'approve');
    $p = Payment::query()->findOrFail($start['payment']['id']);
    expect($p->status)->toBe('pending')->and($p->needs_review)->toBeTrue()->and($p->review_reason)->toContain('Amount mismatch')
        ->and(Order::query()->find($this->order)->status)->toBe('awaiting_payment');
});

it('pays from the account balance in one step and refuses when the balance is short', function () {
    $wallet = DB::table('wallets')->insertGetId(['id' => $id = strtolower((string) Str::ulid()), 'organization_id' => $this->c['org']->id, 'currency' => 'BDT', 'balance' => '1000', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()], 'id');
    ordPay($this->c, $this->order, 'wallet')->assertStatus(422)->assertJsonPath('code', 'payments.insufficient_balance');
    expect(Payment::query()->where('order_id', $this->order)->count())->toBe(0);

    DB::table('wallets')->where('id', $id)->update(['balance' => '2000']);
    ordPay($this->c, $this->order, 'wallet')->assertOk()->assertJsonPath('data.next.type', 'completed');
    expect((string) DB::table('wallets')->where('id', $id)->value('balance'))->toBe('332.5000')
        ->and(Order::query()->find($this->order)->status)->toBe('provisioning')
        ->and(Payment::query()->where('order_id', $this->order)->value('verification_method'))->toBe('wallet');
});

it('takes bank transfers through customer report and staff confirmation', function () {
    $start = ordPay($this->c, $this->order, 'bank-transfer')->assertOk()->json('data');
    expect($start['next']['type'])->toBe('instructions')->and($start['next']['instructions'])->toContain('DEMO BANK DETAILS')->and($start['next']['reference'])->toStartWith('NCL');
    // Asking again shows the same reference instead of opening a second transfer.
    expect(ordPay($this->c, $this->order, 'bank-transfer')->json('data.payment.id'))->toBe($start['payment']['id']);

    $this->postJson(api("organizations/{$this->c['org']->id}/orders/{$this->order}/payments/{$start['payment']['id']}/bank-transfer"), ['reference' => 'DBBL-77881'], ordH($this->c))->assertOk();
    ordPay($this->c, $this->order, 'sandbox')->assertStatus(409)->assertJsonPath('code', 'payments.awaiting_verification');
    $this->postJson(api("organizations/{$this->c['org']->id}/orders/{$this->order}/cancel"), [], ordH($this->c))->assertStatus(409);

    $support = ordStaff('support');
    $url = api("staff/orders/{$this->order}/payments/{$start['payment']['id']}/confirm");
    $this->postJson($url, ['amount_minor' => 166750, 'bank_reference' => 'DBBL-77881', 'confirm' => true], $support['h'])->assertForbidden();

    $billing = ordStaff('billing');
    $this->postJson($url, ['amount_minor' => 166750, 'bank_reference' => 'DBBL-77881'], $billing['h'])->assertStatus(422)->assertJsonValidationErrors(['confirm']);
    $this->postJson($url, ['amount_minor' => 166000, 'bank_reference' => 'DBBL-77881', 'confirm' => true], ordStaff('billing')['h'])->assertOk();
    $p = Payment::query()->findOrFail($start['payment']['id']);
    expect($p->status)->toBe('pending')->and($p->needs_review)->toBeTrue(); // short payment is not accepted

    $this->postJson($url, ['amount_minor' => 166750, 'bank_reference' => 'DBBL-77881', 'confirm' => true], ordStaff('billing')['h'])->assertOk()->assertJsonPath('data.status', 'provisioning');
    $p->refresh();
    expect($p->status)->toBe('succeeded')->and($p->verification_method)->toBe('staff')->and($p->verified_by)->not->toBeNull()
        ->and(DB::table('audit_logs')->where('event', 'payment.confirmed_by_staff')->count())->toBe(2);
    $this->postJson($url, ['amount_minor' => 166750, 'bank_reference' => 'DBBL-77881', 'confirm' => true], ordStaff('billing')['h'])->assertOk();
    expect(DB::table('ledger_transactions')->where('type', 'payment.received')->count())->toBe(1);
});

it('lets staff reject a reported transfer so the customer can pay another way', function () {
    $start = ordPay($this->c, $this->order, 'bank-transfer')->json('data');
    $this->postJson(api("organizations/{$this->c['org']->id}/orders/{$this->order}/payments/{$start['payment']['id']}/bank-transfer"), ['reference' => 'X-1'], ordH($this->c))->assertOk();
    $this->postJson(api("staff/orders/{$this->order}/payments/{$start['payment']['id']}/reject"), ['reason' => 'No matching transfer on our statement.'], ordStaff('billing')['h'])->assertOk();
    expect(Payment::query()->find($start['payment']['id'])->status)->toBe('failed');
    ordPay($this->c, $this->order)->assertOk();
});

it('confirms the same payment only once when confirmations race', function () {
    $start = ordPay($this->c, $this->order)->json('data');
    SandboxPaymentSession::query()->whereKey(basename($start['next']['url']))->update(['status' => 'approved', 'txn_id' => 'SBX-RACE00000001']);
    $p = Payment::query()->findOrFail($start['payment']['id']);
    $svc = app(PaymentService::class);
    $svc->confirm($p, 'gateway_api', 166750, 'BDT', 'SBX-RACE00000001');
    $svc->confirm($p, 'webhook', 166750, 'BDT', 'SBX-RACE00000001');
    ordCheck($this->c, $this->order, $p->id);
    expect(DB::table('payment_allocations')->count())->toBe(1)->and(DB::table('provisioning_jobs')->count())->toBe(1)
        ->and(DB::table('order_status_history')->where(['order_id' => $this->order, 'to_status' => 'paid'])->count())->toBe(1);
});

it('verifies SSLCommerz results with the validation API, not the redirect', function () {
    PaymentGateway::query()->where('code', 'sslcommerz')->first()->forceFill(['enabled' => true, 'config' => ['store_id' => 'test', 'store_password' => 'secret']])->save();
    Http::fake([
        'sandbox.sslcommerz.com/gwprocess/v4/api.php' => Http::response(['status' => 'SUCCESS', 'GatewayPageURL' => 'https://sandbox.sslcommerz.com/EasyCheckOut/abc', 'sessionkey' => 'abc']),
        'sandbox.sslcommerz.com/validator/api/validationserverAPI.php*' => function ($request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);

            return Http::response($q['val_id'] === 'v2'
                ? ['status' => 'VALID', 'tran_id' => Payment::query()->orderByDesc('attempt')->value('reference'), 'val_id' => 'v2', 'amount' => '1667.50', 'currency' => 'BDT',
                    'currency_type' => 'BDT', 'currency_amount' => '1667.50', 'bank_tran_id' => 'BANK-1', 'risk_level' => '0']
                : ['status' => 'INVALID_TRANSACTION']);
        },
    ]);
    $start = ordPay($this->c, $this->order, 'sslcommerz')->assertOk()->json('data');
    expect($start['next']['url'])->toBe('https://sandbox.sslcommerz.com/EasyCheckOut/abc');
    Http::assertSent(fn ($r) => str_contains($r->url(), 'gwprocess') && $r['total_amount'] === '1667.50' && $r['tran_id'] === $start['payment']['reference'] && ! isset($r['card_no']));

    ordCheck($this->c, $this->order, $start['payment']['id'], ['val_id' => 'v1'])->assertJsonPath('data.payment.status', 'failed');
    $retry = ordPay($this->c, $this->order, 'sslcommerz')->json('data');
    $this->post(api('payments/notifications/sslcommerz'), ['tran_id' => $retry['payment']['reference'], 'val_id' => 'v2', 'status' => 'VALID', 'amount' => '1.00'])->assertOk();
    expect(Payment::query()->find($retry['payment']['id'])->status)->toBe('succeeded')->and(Payment::query()->find($retry['payment']['id'])->gateway_txn_id)->toBe('BANK-1');
});

it('refuses payment attempts for orders that are expired, held or not the customer’s', function () {
    Order::query()->whereKey($this->order)->update(['payment_due_at' => now()->subMinute()]);
    ordPay($this->c, $this->order)->assertStatus(409)->assertJsonPath('code', 'payments.order_expired');
    Order::query()->whereKey($this->order)->update(['payment_due_at' => now()->addDay(), 'held_at' => now(), 'hold_reason' => 'Fraud check']);
    ordPay($this->c, $this->order)->assertStatus(409)->assertJsonPath('code', 'order.on_hold');

    $other = ordCustomer();
    $this->getJson(api("organizations/{$other['org']->id}/orders/{$this->order}"), ordH($other))->assertNotFound();
    $this->postJson(api("organizations/{$this->c['org']->id}/orders/{$this->order}/payments"), ['method' => 'sandbox', 'return_url' => 'https://evil.example/x'], ordH($this->c, ['Idempotency-Key' => str_repeat('k', 20)]))
        ->assertStatus(422);
});

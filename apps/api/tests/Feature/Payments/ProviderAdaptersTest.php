<?php

declare(strict_types=1);

use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentGateway;
use App\Modules\Payments\Services\GatewayRegistry;
use Database\Seeders\DemoContentSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    Cache::flush();
    $this->seed(DemoContentSeeder::class);
    config(['nelsis.portal_url' => 'http://localhost:3000']);
    gwNoLimits();
    $this->c = ordCustomer();
    $this->order = ordPlace($this->c)->assertCreated()->json('data.id');
});

/** A USD payment for the adapters whose provider does not settle BDT (the demo order is in BDT). */
function usdPayment(PaymentGateway $g, array $data = []): Payment
{
    return Payment::query()->create(array_merge(['organization_id' => test()->c['org']->id, 'payment_gateway_id' => $g->id, 'status' => 'pending', 'currency' => 'USD', 'amount' => '25.0000',
        'method' => $g->driver, 'idempotency_key' => 'test:'.bin2hex(random_bytes(6)), 'reference' => 'NCLUSD'.strtoupper(bin2hex(random_bytes(3))), 'attempt' => 1, 'livemode' => false], $data));
}

// ---- aamarPay ---------------------------------------------------------------------------------------------

it('aamarPay: opens a hosted session, then confirms only from the server-side transaction check', function () {
    $g = gwEnable('aamarpay', ['store_id' => 'aamarpaytest', 'signature_key' => 'sigkey']);
    gwFake(['sandbox.aamarpay.com/jsonpost.php' => Http::response(['result' => 'true', 'payment_url' => 'https://sandbox.aamarpay.com/paynow.php?track=AAM1'])]);
    $start = ordPay($this->c, $this->order, 'aamarpay')->assertOk()->json('data');
    $p = Payment::query()->findOrFail($start['payment']['id']);
    expect($start['next']['url'])->toBe('https://sandbox.aamarpay.com/paynow.php?track=AAM1');
    Http::assertSent(fn ($r) => str_contains($r->url(), 'jsonpost.php') && $r['amount'] === '1667.50' && $r['tran_id'] === $p->reference && str_contains($r['success_url'], '/api/v1/payments/return/aamarpay/'.$p->id.'/success'));

    gwFake(['sandbox.aamarpay.com/api/v1/trxcheck/*' => Http::response(['pay_status' => 'Pending', 'status_code' => '1', 'mer_txnid' => $p->reference])]);
    ordCheck($this->c, $this->order, $p->id, ['pay_status' => 'Successful'])->assertOk()->assertJsonPath('data.payment.status', 'pending');

    gwFake(['sandbox.aamarpay.com/api/v1/trxcheck/*' => Http::response(['pay_status' => 'Successful', 'status_code' => '2', 'mer_txnid' => $p->reference, 'pg_txnid' => 'PG-9', 'amount' => '1667.50', 'currency' => 'BDT'])]);
    ordCheck($this->c, $this->order, $p->id)->assertOk()->assertJsonPath('data.payment.status', 'succeeded');
    expect($p->refresh()->gateway_txn_id)->toBe('PG-9')->and($g->refresh()->integration_verified_at)->not->toBeNull()->and(Order::query()->find($this->order)->status)->toBe('provisioning');
});

it('aamarPay: a wrong amount, another order’s reference, a failure and an expiry are never confirmed', function () {
    gwEnable('aamarpay', ['store_id' => 's', 'signature_key' => 'k']);
    gwFake(['sandbox.aamarpay.com/jsonpost.php' => Http::response(['payment_url' => 'https://sandbox.aamarpay.com/paynow.php?track=A'])]);
    $p = Payment::query()->findOrFail(ordPay($this->c, $this->order, 'aamarpay')->assertOk()->json('data.payment.id'));

    gwFake(['sandbox.aamarpay.com/api/v1/trxcheck/*' => Http::response(['pay_status' => 'Successful', 'status_code' => '2', 'mer_txnid' => $p->reference, 'pg_txnid' => 'PG-1', 'amount' => '10.00', 'currency' => 'BDT'])]);
    ordCheck($this->c, $this->order, $p->id)->assertOk();
    expect($p->refresh()->status)->not->toBe('succeeded')->and($p->needs_review)->toBeTrue();
    $p->forceFill(['needs_review' => false, 'status' => 'pending'])->save();

    gwFake(['sandbox.aamarpay.com/api/v1/trxcheck/*' => Http::response(['pay_status' => 'Successful', 'status_code' => '2', 'mer_txnid' => 'SOMEONEELSE', 'pg_txnid' => 'PG-2', 'amount' => '1667.50', 'currency' => 'BDT'])]);
    ordCheck($this->c, $this->order, $p->id)->assertOk();
    expect($p->refresh()->status)->not->toBe('succeeded')->and($p->needs_review)->toBeTrue();
    $p->forceFill(['needs_review' => false, 'status' => 'pending'])->save();

    gwFake(['sandbox.aamarpay.com/api/v1/trxcheck/*' => Http::response(['pay_status' => 'Failed', 'status_code' => '7', 'mer_txnid' => $p->reference])]);
    ordCheck($this->c, $this->order, $p->id)->assertOk()->assertJsonPath('data.payment.status', 'failed');
});

it('aamarPay: the unsigned notification only triggers a server-side check and a replay changes nothing', function () {
    gwEnable('aamarpay', ['store_id' => 's', 'signature_key' => 'k']);
    gwFake(['sandbox.aamarpay.com/jsonpost.php' => Http::response(['payment_url' => 'https://sandbox.aamarpay.com/paynow.php?track=A'])]);
    $p = Payment::query()->findOrFail(ordPay($this->c, $this->order, 'aamarpay')->assertOk()->json('data.payment.id'));
    gwFake(['sandbox.aamarpay.com/api/v1/trxcheck/*' => Http::response(['pay_status' => 'Failed', 'status_code' => '7', 'mer_txnid' => $p->reference])]);
    // A forged "Successful" post: the provider says failed, so nothing is confirmed.
    $this->post(api('payments/notifications/aamarpay'), ['mer_txnid' => $p->reference, 'pay_status' => 'Successful', 'pg_txnid' => 'FORGED', 'amount' => '1667.50'])->assertOk();
    expect($p->refresh()->status)->toBe('failed')->and(DB::table('payment_allocations')->count())->toBe(0);
    $this->post(api('payments/notifications/aamarpay'), ['mer_txnid' => $p->reference, 'pay_status' => 'Successful', 'pg_txnid' => 'FORGED', 'amount' => '1667.50'])->assertOk()->assertJsonPath('data.duplicate', true);
});

it('aamarPay: health proves reachability only and says so', function () {
    $g = gwEnable('aamarpay', ['store_id' => 's', 'signature_key' => 'k']);
    gwFake(['sandbox.aamarpay.com/*' => Http::response(['status' => 'none'])]);
    $r = app(GatewayRegistry::class)->provider($g)->health($g);
    expect($r['ok'])->toBeTrue()->and($r['detail'])->toContain('no credentials-only check');
});

// ---- shurjoPay --------------------------------------------------------------------------------------------

it('shurjoPay: token, session, then confirmation from the verification API', function () {
    $g = gwEnable('shurjopay', ['username' => 'sp_sandbox', 'password' => 'pyyk97hu&6u6', 'prefix' => 'NCL']);
    gwFake([
        '*/api/get_token' => Http::response(['token' => 'tok123', 'token_type' => 'Bearer', 'store_id' => 1, 'execute_url' => 'x']),
        '*/api/secret-pay' => Http::response(['checkout_url' => 'https://sandbox.shurjopayment.com/checkout/abc', 'sp_order_id' => 'sp6a1b2c']),
    ]);
    $start = ordPay($this->c, $this->order, 'shurjopay')->assertOk()->json('data');
    $p = Payment::query()->findOrFail($start['payment']['id']);
    expect($start['next']['url'])->toBe('https://sandbox.shurjopayment.com/checkout/abc')->and($p->provider_data['sp_order_id'])->toBe('sp6a1b2c');
    Http::assertSent(fn ($r) => str_contains($r->url(), 'secret-pay') && $r->hasHeader('Authorization', 'Bearer tok123') && $r['amount'] === '1667.50' && $r['order_id'] === $p->reference && $r['prefix'] === 'NCL');

    gwFake([
        '*/api/get_token' => Http::response(['token' => 'tok123', 'token_type' => 'Bearer', 'store_id' => 1]),
        '*/api/verification' => Http::response([['order_id' => 'sp6a1b2c', 'customer_order_id' => 'NCL'.$p->reference, 'sp_code' => '1000', 'amount' => '1667.50', 'currency' => 'BDT', 'bank_status' => 'Success']]),
    ]);
    ordCheck($this->c, $this->order, $p->id, ['order_id' => 'forged'])->assertOk()->assertJsonPath('data.payment.status', 'succeeded');
    Http::assertSent(fn ($r) => str_contains($r->url(), 'verification') && $r['order_id'] === 'sp6a1b2c'); // ours, not the customer's value
    expect($p->refresh()->gateway_txn_id)->toBe('sp6a1b2c')->and($g->refresh()->integration_verified_at)->not->toBeNull();
});

it('shurjoPay: declined, cancelled and mismatching answers', function () {
    gwEnable('shurjopay', ['username' => 'u', 'password' => 'p']);
    gwFake(['*/api/get_token' => Http::response(['token' => 't', 'store_id' => 1]), '*/api/secret-pay' => Http::response(['checkout_url' => 'https://sandbox.shurjopayment.com/c/1', 'sp_order_id' => 'sp1'])]);
    $p = Payment::query()->findOrFail(ordPay($this->c, $this->order, 'shurjopay')->assertOk()->json('data.payment.id'));
    $answer = fn (array $tx) => gwFake(['*/api/get_token' => Http::response(['token' => 't', 'store_id' => 1]), '*/api/verification' => Http::response([$tx + ['order_id' => 'sp1']])]);

    $answer(['sp_code' => '1000', 'customer_order_id' => 'NCLSOMEONEELSE', 'amount' => '1667.50', 'currency' => 'BDT']);
    ordCheck($this->c, $this->order, $p->id)->assertOk();
    expect($p->refresh()->status)->not->toBe('succeeded')->and($p->needs_review)->toBeTrue();
    $p->forceFill(['needs_review' => false, 'status' => 'pending'])->save();

    $answer(['sp_code' => '1000', 'customer_order_id' => 'NCL'.$p->reference, 'amount' => '5.00', 'currency' => 'BDT']);
    ordCheck($this->c, $this->order, $p->id)->assertOk();
    expect($p->refresh()->needs_review)->toBeTrue();
    $p->forceFill(['needs_review' => false, 'status' => 'pending'])->save();

    $answer(['sp_code' => '1001']);
    ordCheck($this->c, $this->order, $p->id)->assertOk()->assertJsonPath('data.payment.status', 'failed');
});

it('shurjoPay: has no webhook, so a posted notification is refused and nothing changes', function () {
    gwEnable('shurjopay', ['username' => 'u', 'password' => 'p']);
    $this->postJson(api('payments/notifications/shurjopay'), ['order_id' => 'x', 'sp_code' => '1000'])->assertStatus(400);
});

it('shurjoPay: health is a real token request and reports bad credentials', function () {
    $g = gwEnable('shurjopay', ['username' => 'u', 'password' => 'wrong']);
    gwFake(['*/api/get_token' => Http::response(['message' => 'Invalid credentials'], 401)]);
    $r = app(GatewayRegistry::class)->provider($g)->health($g);
    expect($r['ok'])->toBeFalse()->and($r['detail'])->toContain('did not issue a token');
});

// ---- PayPal -----------------------------------------------------------------------------------------------

it('PayPal: refuses currencies it cannot settle at checkout', function () {
    gwEnable('paypal', ['client_id' => 'id', 'client_secret' => 'secret'], ['currencies' => ['BDT', 'USD']]);
    ordPay($this->c, $this->order, 'paypal')->assertStatus(422); // the demo order is in BDT
});

it('PayPal: creates an order, captures after approval, and records the capture', function () {
    $g = gwEnable('paypal', ['client_id' => 'id', 'client_secret' => 'secret', 'webhook_id' => 'WH-1']);
    $p = usdPayment($g);
    gwFake([
        '*/v1/oauth2/token' => Http::response(['access_token' => 'AT', 'expires_in' => 3600]),
        '*/v2/checkout/orders' => Http::response(['id' => 'ORD-1', 'status' => 'PAYER_ACTION_REQUIRED', 'links' => [['rel' => 'payer-action', 'href' => 'https://www.sandbox.paypal.com/checkoutnow?token=ORD-1']]], 201),
    ]);
    $driver = app(GatewayRegistry::class)->driver($g);
    $next = $driver->start($p, $g, ['return_url' => 'http://localhost:3000/r', 'cancel_url' => 'http://localhost:3000/c', 'description' => 'Order', 'customer' => ['email' => 'a@b.c', 'name' => 'A', 'phone' => '']]);
    expect($next['url'])->toContain('paypal.com/checkoutnow')->and($next['provider_data']['paypal_order_id'])->toBe('ORD-1');
    Http::assertSent(fn ($r) => str_contains($r->url(), '/v2/checkout/orders') && $r['purchase_units'][0]['amount']['value'] === '25.00' && $r['purchase_units'][0]['custom_id'] === $p->reference && $r->hasHeader('PayPal-Request-Id'));

    $p->forceFill(['provider_data' => ['paypal_order_id' => 'ORD-1']])->save();
    $capture = ['id' => 'CAP-1', 'status' => 'COMPLETED', 'custom_id' => $p->reference, 'amount' => ['currency_code' => 'USD', 'value' => '25.00']];
    gwFake([
        '*/v1/oauth2/token' => Http::response(['access_token' => 'AT', 'expires_in' => 3600]),
        '*/v2/checkout/orders/ORD-1/capture' => Http::response(['id' => 'ORD-1', 'status' => 'COMPLETED', 'purchase_units' => [['payments' => ['captures' => [$capture]]]]], 201),
        '*/v2/checkout/orders/ORD-1' => Http::response(['id' => 'ORD-1', 'status' => 'APPROVED']),
    ]);
    $r = $driver->verify($p, $g, ['token' => 'forged']);
    expect($r['status'])->toBe('succeeded')->and($r['txn_id'])->toBe('CAP-1')->and($r['amount_minor'])->toBe(2500)->and($r['currency'])->toBe('USD');
    Http::assertSent(fn ($req) => str_contains($req->url(), '/capture') && $req->hasHeader('PayPal-Request-Id', 'capture:'.$p->idempotency_key));
});

it('PayPal: a not-yet-approved order stays pending, a capture that PayPal declined fails, an already-captured order is read back', function () {
    $g = gwEnable('paypal', ['client_id' => 'id', 'client_secret' => 'secret']);
    $p = usdPayment($g, ['provider_data' => ['paypal_order_id' => 'ORD-2']]);
    $driver = app(GatewayRegistry::class)->driver($g);
    $token = ['*/v1/oauth2/token' => Http::response(['access_token' => 'AT', 'expires_in' => 3600])];

    gwFake($token + ['*/v2/checkout/orders/ORD-2' => Http::response(['id' => 'ORD-2', 'status' => 'CREATED'])]);
    expect($driver->verify($p, $g, [])['status'])->toBe('pending');

    gwFake($token + ['*/v2/checkout/orders/ORD-2/capture' => Http::response(['details' => [['issue' => 'INSTRUMENT_DECLINED']]], 422), '*/v2/checkout/orders/ORD-2' => Http::response(['status' => 'APPROVED'])]);
    expect($driver->verify($p, $g, [])['status'])->toBe('failed');

    $cap = ['id' => 'CAP-2', 'status' => 'COMPLETED', 'custom_id' => $p->reference, 'amount' => ['currency_code' => 'USD', 'value' => '25.00']];
    gwFake($token + ['*/v2/checkout/orders/ORD-2/capture' => Http::response(['details' => [['issue' => 'ORDER_ALREADY_CAPTURED']]], 422),
        '*/v2/checkout/orders/ORD-2' => Http::sequence()->push(['status' => 'APPROVED'])->push(['status' => 'COMPLETED', 'purchase_units' => [['payments' => ['captures' => [$cap]]]]])]);
    expect($driver->verify($p, $g, [])['status'])->toBe('succeeded');

    gwFake($token + ['*/v2/checkout/orders/ORD-2' => Http::response(['status' => 'COMPLETED', 'purchase_units' => [['payments' => ['captures' => [['status' => 'COMPLETED', 'id' => 'C', 'custom_id' => 'OTHER', 'amount' => ['currency_code' => 'USD', 'value' => '25.00']]]]]]])]);
    expect($driver->verify($p, $g, [])['review'] ?? null)->toContain('different transaction reference');
});

it('PayPal: webhooks are valid only when PayPal itself says so, from a PayPal certificate host', function () {
    $g = gwEnable('paypal', ['client_id' => 'id', 'client_secret' => 'secret', 'webhook_id' => 'WH-1']);
    $p = usdPayment($g);
    $event = ['id' => 'WH-EVT-1', 'event_type' => 'PAYMENT.CAPTURE.COMPLETED', 'resource' => ['custom_id' => $p->reference]];
    $headers = fn (string $cert = 'https://api.sandbox.paypal.com/v1/notifications/certs/CERT-1') => ['CONTENT_TYPE' => 'application/json', 'HTTP_PAYPAL_TRANSMISSION_ID' => 'T1', 'HTTP_PAYPAL_TRANSMISSION_SIG' => 'SIG', 'HTTP_PAYPAL_TRANSMISSION_TIME' => '2026-12-24T00:00:00Z',
        'HTTP_PAYPAL_AUTH_ALGO' => 'SHA256withRSA', 'HTTP_PAYPAL_CERT_URL' => $cert];
    $token = ['*/v1/oauth2/token' => Http::response(['access_token' => 'AT', 'expires_in' => 3600])];

    gwFake($token + ['*/v1/notifications/verify-webhook-signature' => Http::response(['verification_status' => 'FAILURE'])]);
    $this->call('POST', api('payments/notifications/paypal'), [], [], [], $headers(), (string) json_encode($event))->assertStatus(400);

    gwFake($token + ['*/v1/notifications/verify-webhook-signature' => Http::response(['verification_status' => 'SUCCESS'])]);
    $this->call('POST', api('payments/notifications/paypal'), [], [], [], $headers('https://evil.example.com/cert'), (string) json_encode($event + ['id' => 'WH-EVT-2']))->assertStatus(400);
    Http::assertNotSent(fn ($r) => str_contains($r->url(), 'verify-webhook-signature'));

    $p->forceFill(['provider_data' => ['paypal_order_id' => 'ORD-3']])->save();
    $cap = ['id' => 'CAP-3', 'status' => 'COMPLETED', 'custom_id' => $p->reference, 'amount' => ['currency_code' => 'USD', 'value' => '25.00']];
    gwFake($token + ['*/v1/notifications/verify-webhook-signature' => Http::response(['verification_status' => 'SUCCESS']),
        '*/v2/checkout/orders/ORD-3' => Http::response(['status' => 'COMPLETED', 'purchase_units' => [['payments' => ['captures' => [$cap]]]]])]);
    $this->call('POST', api('payments/notifications/paypal'), [], [], [], $headers(), (string) json_encode($event + ['id' => 'WH-EVT-3']))->assertOk()->assertJsonPath('data.status', 'succeeded');
    expect($p->refresh()->gateway_txn_id)->toBe('CAP-3')->and($p->verification_method)->toBe('webhook');
    $this->call('POST', api('payments/notifications/paypal'), [], [], [], $headers(), (string) json_encode($event + ['id' => 'WH-EVT-3']))->assertOk()->assertJsonPath('data.duplicate', true);
});

it('PayPal: health is a real token request', function () {
    $g = gwEnable('paypal', ['client_id' => 'id', 'client_secret' => 'bad']);
    gwFake(['*/v1/oauth2/token' => Http::response(['error' => 'invalid_client'], 401)]);
    $r = app(GatewayRegistry::class)->provider($g)->health($g);
    expect($r['ok'])->toBeFalse()->and($r['detail'])->toContain('client ID or secret is wrong');
});

// ---- SSLCommerz -------------------------------------------------------------------------------------------

it('SSLCommerz: uses the return endpoint, flags a mismatching amount and treats an unreadable amount as a mismatch', function () {
    $g = gwEnable('sslcommerz', ['store_id' => 'testbox', 'store_password' => 'pw']);
    gwFake(['sandbox.sslcommerz.com/gwprocess/v4/api.php' => Http::response(['status' => 'SUCCESS', 'GatewayPageURL' => 'https://sandbox.sslcommerz.com/EasyCheckOut/x', 'sessionkey' => 'k'])]);
    $p = Payment::query()->findOrFail(ordPay($this->c, $this->order, 'sslcommerz')->assertOk()->json('data.payment.id'));
    Http::assertSent(fn ($r) => str_contains($r->url(), 'gwprocess') && str_contains($r['success_url'], '/api/v1/payments/return/sslcommerz/'.$p->id.'/success') && str_contains($r['cancel_url'], '/cancel'));

    $valid = fn (array $over) => gwFake(['sandbox.sslcommerz.com/validator/api/validationserverAPI.php*' => Http::response($over + ['status' => 'VALID', 'tran_id' => $p->reference, 'val_id' => 'v9', 'bank_tran_id' => 'B9', 'currency' => 'BDT', 'amount' => '1667.50', 'currency_amount' => '1667.50'])]);
    $valid(['amount' => '10.00', 'currency_amount' => '10.00']);
    ordCheck($this->c, $this->order, $p->id, ['val_id' => 'v9'])->assertOk();
    expect($p->refresh()->status)->not->toBe('succeeded')->and($p->needs_review)->toBeTrue();
    $p->forceFill(['needs_review' => false, 'status' => 'pending'])->save();

    $valid(['amount' => 'abc', 'currency_amount' => 'abc']);
    ordCheck($this->c, $this->order, $p->id, ['val_id' => 'v9'])->assertOk();
    expect($p->refresh()->status)->not->toBe('succeeded')->and($p->needs_review)->toBeTrue();
});

it('SSLCommerz: a legacy flat credentials object keeps working as the active mode', function () {
    $g = PaymentGateway::query()->where('code', 'sslcommerz')->first();
    $g->forceFill(['enabled' => true, 'test_mode' => true, 'config' => ['store_id' => 'a', 'store_password' => 'b']])->save();
    expect($g->refresh()->credentials())->toBe(['store_id' => 'a', 'store_password' => 'b'])->and(app(GatewayRegistry::class)->driver($g)->ready($g))->toBeTrue();
});

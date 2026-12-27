<?php

declare(strict_types=1);

use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Gateways\GatewayDriver;
use App\Modules\Payments\Gateways\RefundsViaProvider;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentGateway;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Services\GatewayRegistry;
use App\Modules\Payments\Services\RefundService;
use Database\Seeders\DemoContentSeeder;
use Illuminate\Http\Request;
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

/** An order paid through Stripe (faked), so refunds have a confirmed provider payment to work on. */
function paidThroughStripe(): Payment
{
    gwEnable('stripe', ['secret_key' => 'sk_test_abc', 'webhook_secret' => 'whsec_test'], ['currencies' => ['BDT', 'USD'], 'supports_refunds' => true]);
    gwFake(['api.stripe.com/v1/checkout/sessions' => Http::response(['id' => 'cs_1', 'url' => 'https://checkout.stripe.com/c/pay/cs_1'])]);
    $p = Payment::query()->findOrFail(ordPay(test()->c, test()->order, 'stripe')->assertOk()->json('data.payment.id'));
    gwFake(['api.stripe.com/v1/checkout/sessions/cs_1*' => Http::response(['id' => 'cs_1', 'status' => 'complete', 'payment_status' => 'paid', 'livemode' => false, 'client_reference_id' => $p->reference,
        'amount_total' => 166750, 'currency' => 'bdt', 'payment_intent' => ['id' => 'pi_1', 'status' => 'succeeded']])]);
    ordCheck(test()->c, test()->order, $p->id)->assertOk()->assertJsonPath('data.payment.status', 'succeeded');

    return $p->refresh();
}

function refundIt(Payment $p, int $minor = 166750): Refund
{
    $svc = app(RefundService::class);
    $refund = $svc->request(Order::query()->find($p->order_id), $p, $minor, 'Customer asked for it', 'original_method', ordStaff('support')['staff']);

    return $svc->approve($refund, ordStaff('support')['staff'], 'ok');
}

// ---- refunds ----------------------------------------------------------------------------------------------

it('refunds through Stripe’s API with an idempotency key, then settles the ledger once', function () {
    $p = paidThroughStripe();
    gwFake(['api.stripe.com/v1/refunds' => Http::response(['id' => 're_1', 'status' => 'succeeded', 'amount' => 166750, 'currency' => 'bdt', 'payment_intent' => 'pi_1'])]);
    $r = refundIt($p)->refresh();
    Http::assertSent(fn ($req) => str_contains($req->url(), '/v1/refunds') && $req['payment_intent'] === 'pi_1' && $req['amount'] === 166750 && $req->hasHeader('Idempotency-Key', 'refund:'.$r->id));
    expect($r->status)->toBe('succeeded')->and($r->gateway_ref)->toBe('re_1')->and($p->refresh()->status)->toBe('refunded')->and(Order::query()->find($this->order)->status)->toBe('refunded')
        ->and(DB::table('ledger_transactions')->where('idempotency_key', 'refund.paid:'.$r->id)->count())->toBe(1);
    app(RefundService::class)->executeProvider($r->id); // a second run changes nothing
    expect(DB::table('ledger_transactions')->where('idempotency_key', 'refund.paid:'.$r->id)->count())->toBe(1);
});

it('keeps a provider refund processing until the provider says it is done', function () {
    $p = paidThroughStripe();
    gwFake(['api.stripe.com/v1/refunds' => Http::response(['id' => 're_2', 'status' => 'pending'])]);
    $r = refundIt($p, 50000)->refresh();
    expect($r->status)->toBe('processing')->and($r->gateway_ref)->toBe('re_2')->and($p->refresh()->status)->toBe('succeeded');

    gwFake(['api.stripe.com/v1/refunds/re_2' => Http::response(['id' => 're_2', 'status' => 'succeeded'])]);
    $this->artisan('nelsis:payments:reconcile')->assertSuccessful();
    expect($r->refresh()->status)->toBe('succeeded')->and($p->refresh()->status)->toBe('partially_refunded');
});

it('records a refusal from the provider and lets staff retry with a new key', function () {
    $p = paidThroughStripe();
    gwFake(['api.stripe.com/v1/refunds' => Http::response(['error' => ['code' => 'charge_already_refunded', 'message' => 'Charge has already been refunded.']], 400)]);
    $r = refundIt($p)->refresh();
    expect($r->status)->toBe('failed')->and($r->failure_reason)->toContain('already been refunded')->and($p->refresh()->status)->toBe('succeeded');

    gwFake(['api.stripe.com/v1/refunds' => Http::response(['id' => 're_3', 'status' => 'succeeded'])]);
    $this->postJson(api("staff/payments/refunds/{$r->id}/retry"), [], ordStaff('billing')['h'])->assertOk();
    expect($r->refresh()->status)->toBe('succeeded')->and($r->idempotency_key)->not->toBe('refund:'.$r->id);
});

it('never re-sends an SSLCommerz refund whose answer was lost, and holds it for staff', function () {
    PaymentGateway::query()->where('code', 'sslcommerz')->first()->forceFill(['enabled' => true, 'test_mode' => true, 'supports_refunds' => true, 'config' => ['sandbox' => ['store_id' => 'a', 'store_password' => 'b']]])->save();
    gwFake(['sandbox.sslcommerz.com/gwprocess/v4/api.php' => Http::response(['status' => 'SUCCESS', 'GatewayPageURL' => 'https://sandbox.sslcommerz.com/x', 'sessionkey' => 'k'])]);
    $p = Payment::query()->findOrFail(ordPay($this->c, $this->order, 'sslcommerz')->assertOk()->json('data.payment.id'));
    gwFake(['sandbox.sslcommerz.com/validator/api/validationserverAPI.php*' => Http::response(['status' => 'VALID', 'tran_id' => $p->reference, 'val_id' => 'v1', 'bank_tran_id' => 'BANK-77', 'currency' => 'BDT', 'amount' => '1667.50', 'currency_amount' => '1667.50'])]);
    ordCheck($this->c, $this->order, $p->id, ['val_id' => 'v1'])->assertOk()->assertJsonPath('data.payment.status', 'succeeded');

    gwFake(['sandbox.sslcommerz.com/validator/api/merchantTransIDvalidationAPI.php*' => Http::response('Bad gateway', 502)]);
    $r = refundIt($p->refresh())->refresh();
    expect($r->status)->toBe('processing')->and($r->needs_review)->toBeTrue();
    $count = fn () => collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), 'bank_tran_id'))->count();
    expect($count())->toBe(1);
    app(RefundService::class)->executeProvider($r->id);
    $this->artisan('nelsis:payments:reconcile')->assertSuccessful();
    expect($count())->toBe(1); // never sent again
});

it('sends an SSLCommerz refund once, then follows it with the refund query', function () {
    PaymentGateway::query()->where('code', 'sslcommerz')->first()->forceFill(['enabled' => true, 'test_mode' => true, 'supports_refunds' => true, 'config' => ['sandbox' => ['store_id' => 'a', 'store_password' => 'b']]])->save();
    gwFake(['sandbox.sslcommerz.com/gwprocess/v4/api.php' => Http::response(['status' => 'SUCCESS', 'GatewayPageURL' => 'https://sandbox.sslcommerz.com/x', 'sessionkey' => 'k'])]);
    $p = Payment::query()->findOrFail(ordPay($this->c, $this->order, 'sslcommerz')->assertOk()->json('data.payment.id'));
    gwFake(['sandbox.sslcommerz.com/validator/api/validationserverAPI.php*' => Http::response(['status' => 'VALID', 'tran_id' => $p->reference, 'val_id' => 'v1', 'bank_tran_id' => 'BANK-77', 'currency' => 'BDT', 'amount' => '1667.50', 'currency_amount' => '1667.50'])]);
    ordCheck($this->c, $this->order, $p->id, ['val_id' => 'v1'])->assertOk();

    gwFake(['sandbox.sslcommerz.com/validator/api/merchantTransIDvalidationAPI.php*' => Http::response(['APIConnect' => 'DONE', 'status' => 'success', 'refund_ref_id' => '20261224REF1'])]);
    $r = refundIt($p->refresh())->refresh();
    Http::assertSent(fn ($req) => str_contains($req->url(), 'bank_tran_id=BANK-77') && str_contains($req->url(), 'refund_amount=1667.50'));
    expect($r->status)->toBe('processing')->and($r->gateway_ref)->toBe('20261224REF1')->and($r->needs_review)->toBeFalse();

    gwFake(['sandbox.sslcommerz.com/validator/api/merchantTransIDvalidationAPI.php*' => Http::response(['status' => 'refunded', 'refund_ref_id' => '20261224REF1'])]);
    $this->artisan('nelsis:payments:reconcile')->assertSuccessful();
    expect($r->refresh()->status)->toBe('succeeded')->and($p->refresh()->status)->toBe('refunded');
});

it('leaves refunds on providers without a refund API as manual', function () {
    $g = gwEnable('aamarpay', ['store_id' => 's', 'signature_key' => 'k']);
    expect($g->supports_refunds)->toBeFalse()->and(app(GatewayRegistry::class)->driver($g))->not->toBeInstanceOf(RefundsViaProvider::class);
    $g2 = PaymentGateway::query()->where('code', 'shurjopay')->first();
    expect(app(GatewayRegistry::class)->driver($g2))->not->toBeInstanceOf(RefundsViaProvider::class);
});

// ---- currency, health, availability ----------------------------------------------------------------------

it('only offers a provider for currencies both we and the provider support, and never widens beyond the provider', function () {
    gwEnable('shurjopay', ['username' => 'u', 'password' => 'p'], ['currencies' => ['BDT', 'USD']]);
    $reg = app(GatewayRegistry::class);
    expect($reg->available('BDT')->pluck('code')->all())->toContain('shurjopay')->and($reg->available('USD')->pluck('code')->all())->not->toContain('shurjopay');

    $staff = ordStaff('super-admin');
    $this->patchJson(api('staff/payment-gateways/shurjopay'), ['currencies' => ['BDT', 'USD']], $staff['h'])->assertStatus(422);
    $this->patchJson(api('staff/payment-gateways/shurjopay'), ['currencies' => ['BDT']], ordStaff('super-admin')['h'])->assertOk()->assertJsonPath('data.currencies', ['BDT']);
});

it('takes a gateway off the checkout after repeated failed health checks and brings it back on recovery', function () {
    $g = gwEnable('shurjopay', ['username' => 'u', 'password' => 'p']);
    $reg = app(GatewayRegistry::class);
    gwFake(['*/api/get_token' => Http::response(['message' => 'down'], 503)]);
    foreach ([1, 2] as $n) {
        $this->artisan('nelsis:payments:health')->assertSuccessful();
        expect($g->refresh()->health_status)->toBe('degraded')->and($g->health_failures)->toBe($n)->and($reg->available('BDT')->pluck('code')->all())->toContain('shurjopay');
    }
    $this->artisan('nelsis:payments:health')->assertSuccessful();
    expect($g->refresh()->health_status)->toBe('down')->and($reg->available('BDT')->pluck('code')->all())->not->toContain('shurjopay');
    $this->getJson(api('organizations/'.$this->c['org']->id.'/billing/payments'), ordH($this->c))->assertOk();

    gwFake(['*/api/get_token' => Http::response(['token' => 't', 'store_id' => 1])]);
    $this->artisan('nelsis:payments:health')->assertSuccessful();
    expect($g->refresh()->health_status)->toBe('ok')->and($g->health_failures)->toBe(0)->and($reg->available('BDT')->pluck('code')->all())->toContain('shurjopay');
});

it('health checks can be run by staff and never leak credentials', function () {
    gwEnable('stripe', ['secret_key' => 'sk_test_SECRETVALUE', 'webhook_secret' => 'whsec_SECRET2']);
    gwFake(['api.stripe.com/v1/balance' => Http::response(['object' => 'balance'])]);
    $res = $this->postJson(api('staff/payment-gateways/stripe/health'), [], ordStaff('super-admin')['h'])->assertOk()->assertJsonPath('data.health.status', 'ok');
    expect($res->getContent())->not->toContain('SECRETVALUE')->and($res->getContent())->not->toContain('SECRET2');
    $list = $this->getJson(api('staff/payment-gateways'), ordStaff('super-admin')['h'])->assertOk();
    expect($list->getContent())->not->toContain('SECRETVALUE');
    expect(collect($list->json('data'))->firstWhere('code', 'stripe')['credential_fields']['sandbox']['secret_key']['set'])->toBeTrue();
});

// ---- go live ----------------------------------------------------------------------------------------------

it('walks every gate before a provider can go live, and only in an allowed environment', function () {
    $g = gwEnable('stripe', ['secret_key' => 'sk_test_abc', 'webhook_secret' => 'whsec_test']);
    $go = fn (array $body = ['confirm' => 'stripe']) => $this->postJson(api('staff/payment-gateways/stripe/go-live'), $body, ordStaff('super-admin')['h']);

    $go()->assertStatus(422)->assertJsonPath('code', 'payments.live_blocked_environment');
    config(['nelsis.payments.live_environments' => ['testing']]);
    $go(['confirm' => 'nope'])->assertStatus(422)->assertJsonPath('code', 'payments.confirm_mismatch');
    $go()->assertStatus(422)->assertJsonPath('code', 'payments.live_credentials_missing');
    $g->forceFill(['config' => ['sandbox' => ['secret_key' => 'sk_test_abc'], 'live' => ['secret_key' => 'sk_live_abc']]])->save();
    $go()->assertStatus(422)->assertJsonPath('code', 'payments.not_integration_tested');
    $g->forceFill(['integration_verified_at' => now()])->save();

    gwFake(['api.stripe.com/v1/balance' => Http::response(['error' => ['message' => 'Invalid API Key']], 401)]);
    $go()->assertStatus(422)->assertJsonPath('code', 'payments.live_health_failed');
    expect($g->refresh()->test_mode)->toBeTrue();

    gwFake(['api.stripe.com/v1/balance' => Http::response(['object' => 'balance'])]);
    $go()->assertOk()->assertJsonPath('data.test_mode', false);
    Http::assertSent(fn ($r) => str_contains($r->url(), '/v1/balance') && $r->hasHeader('Authorization', 'Bearer sk_live_abc')); // the live credentials were the ones tested
    expect($g->refresh()->live_enabled_at)->not->toBeNull()->and($g->test_mode)->toBeFalse();
    $go()->assertStatus(409);
});

it('cannot reach live mode by an ordinary settings update, and live gateways are hidden outside production', function () {
    $g = gwEnable('stripe', ['secret_key' => 'sk_test_abc']);
    $this->patchJson(api('staff/payment-gateways/stripe'), ['test_mode' => false], ordStaff('super-admin')['h'])->assertStatus(422)->assertJsonPath('code', 'payments.use_go_live');

    $g->forceFill(['test_mode' => false, 'live_enabled_at' => now(), 'config' => ['sandbox' => ['secret_key' => 'sk_test_abc'], 'live' => ['secret_key' => 'sk_live_abc']]])->save();
    expect(app(GatewayRegistry::class)->available('USD')->pluck('code')->all())->not->toContain('stripe'); // "testing" is not a live environment
    config(['nelsis.payments.live_environments' => ['testing']]);
    expect(app(GatewayRegistry::class)->available('USD')->pluck('code')->all())->toContain('stripe');
});

it('forgets the integration proof when sandbox credentials change, and refuses a key of the wrong mode', function () {
    $g = gwEnable('stripe', ['secret_key' => 'sk_test_abc'], ['integration_verified_at' => now()]);
    $this->patchJson(api('staff/payment-gateways/stripe'), ['credentials' => ['sandbox' => ['secret_key' => 'sk_test_def']]], ordStaff('super-admin')['h'])->assertOk();
    expect($g->refresh()->integration_verified_at)->toBeNull();
    $this->patchJson(api('staff/payment-gateways/stripe'), ['credentials' => ['sandbox' => ['secret_key' => 'sk_live_zzz']]], ordStaff('super-admin')['h'])->assertStatus(422)->assertJsonPath('code', 'payments.not_configured');
    $this->patchJson(api('staff/payment-gateways/stripe'), ['credentials' => ['sandbox' => ['bogus' => 'x']]], ordStaff('super-admin')['h'])->assertStatus(422);
    $this->patchJson(api('staff/payment-gateways/stripe'), ['enabled' => false], ordStaff('support')['h'])->assertForbidden();
});

// ---- return redirect --------------------------------------------------------------------------------------

it('turns a provider’s POST return into a redirect to the stored page and trusts nothing in the request', function () {
    gwEnable('sslcommerz', ['store_id' => 'a', 'store_password' => 'b']);
    gwFake(['sandbox.sslcommerz.com/gwprocess/v4/api.php' => Http::response(['status' => 'SUCCESS', 'GatewayPageURL' => 'https://sandbox.sslcommerz.com/x', 'sessionkey' => 'k'])]);
    $p = Payment::query()->findOrFail(ordPay($this->c, $this->order, 'sslcommerz')->assertOk()->json('data.payment.id'));
    $base = 'http://localhost:3000/account/orders/'.$this->order.'/return';

    $r = $this->post(api("payments/return/sslcommerz/{$p->id}/success"), ['status' => 'VALID', 'val_id' => 'x', 'redirect' => 'https://evil.example.com']);
    $r->assertStatus(303)->assertRedirect($base.'?payment='.$p->id);
    $this->get(api("payments/return/sslcommerz/{$p->id}/cancel"))->assertStatus(303)->assertRedirect($base.'?payment='.$p->id.'&cancelled=1');
    $this->post(api("payments/return/sslcommerz/{$p->id}/fail"))->assertStatus(303);
    expect($p->refresh()->status)->toBe('pending'); // a redirect never changes a payment

    $this->post(api("payments/return/aamarpay/{$p->id}/success"))->assertStatus(303)->assertRedirect('http://localhost:3000/account/billing'); // wrong gateway for this payment
    $this->post(api('payments/return/sslcommerz/'.Str::ulid().'/success'))->assertStatus(303)->assertRedirect('http://localhost:3000/account/billing');
    $p->forceFill(['provider_data' => ['return_base' => 'https://evil.example.com/x']])->save();
    $this->post(api("payments/return/sslcommerz/{$p->id}/success"))->assertStatus(303)->assertRedirect('http://localhost:3000/account/billing');
});

// ---- reconciliation ---------------------------------------------------------------------------------------

it('finds a payment whose return and notification were both lost, and closes abandoned ones', function () {
    gwEnable('stripe', ['secret_key' => 'sk_test_abc'], ['currencies' => ['BDT', 'USD']]);
    gwFake(['api.stripe.com/v1/checkout/sessions' => Http::response(['id' => 'cs_r1', 'url' => 'https://checkout.stripe.com/c/pay/cs_r1'])]);
    $paid = Payment::query()->findOrFail(ordPay($this->c, $this->order, 'stripe')->assertOk()->json('data.payment.id'));
    Payment::query()->whereKey($paid->id)->update(['created_at' => now()->subMinutes(45)]);

    $o2 = ordPlace($this->c)->assertCreated()->json('data.id');
    gwFake(['api.stripe.com/v1/checkout/sessions' => Http::response(['id' => 'cs_r2', 'url' => 'https://checkout.stripe.com/c/pay/cs_r2'])]);
    $stale = Payment::query()->findOrFail(ordPay($this->c, $o2, 'stripe')->assertOk()->json('data.payment.id'));
    Payment::query()->whereKey($stale->id)->update(['created_at' => now()->subHours(40)]);
    $fresh = ordPlace($this->c)->assertCreated()->json('data.id');
    gwFake(['api.stripe.com/v1/checkout/sessions' => Http::response(['id' => 'cs_r3', 'url' => 'https://checkout.stripe.com/c/pay/cs_r3'])]);
    $young = Payment::query()->findOrFail(ordPay($this->c, $fresh, 'stripe')->assertOk()->json('data.payment.id'));

    gwFake(['api.stripe.com/v1/checkout/sessions/cs_r1*' => Http::response(['id' => 'cs_r1', 'status' => 'complete', 'payment_status' => 'paid', 'livemode' => false, 'client_reference_id' => $paid->reference, 'amount_total' => 166750, 'currency' => 'bdt', 'payment_intent' => ['id' => 'pi_r1']]),
        'api.stripe.com/v1/checkout/sessions/cs_r2*' => Http::response(['id' => 'cs_r2', 'status' => 'open', 'payment_status' => 'unpaid', 'livemode' => false, 'client_reference_id' => $stale->reference, 'payment_intent' => null])]);
    $this->artisan('nelsis:payments:reconcile')->assertSuccessful();
    expect($paid->refresh()->status)->toBe('succeeded')->and($paid->verification_method)->toBe('gateway_api')->and(Order::query()->find($this->order)->status)->toBe('provisioning')
        ->and($stale->refresh()->status)->toBe('cancelled')->and($young->refresh()->status)->toBe('pending');
    $this->artisan('nelsis:payments:reconcile')->assertSuccessful(); // running it again changes nothing
    expect(DB::table('payment_allocations')->count())->toBe(1);
});

it('keeps asking later when the provider is unreachable during reconciliation', function () {
    gwEnable('stripe', ['secret_key' => 'sk_test_abc'], ['currencies' => ['BDT', 'USD']]);
    gwFake(['api.stripe.com/v1/checkout/sessions' => Http::response(['id' => 'cs_u', 'url' => 'https://checkout.stripe.com/c/pay/cs_u'])]);
    $p = Payment::query()->findOrFail(ordPay($this->c, $this->order, 'stripe')->assertOk()->json('data.payment.id'));
    Payment::query()->whereKey($p->id)->update(['created_at' => now()->subHours(40)]);
    gwFake(['api.stripe.com/*' => Http::response('', 503)]);
    $this->artisan('nelsis:payments:reconcile')->assertSuccessful();
    expect($p->refresh()->status)->toBe('pending')->and($p->reconcile_attempts)->toBe(1); // an outage never cancels a payment
});

// ---- staff review and history -----------------------------------------------------------------------------

it('lets staff review payments, ask the provider again and clear a review with a written reason', function () {
    $p = paidThroughStripe();
    $p->forceFill(['needs_review' => true, 'review_reason' => 'Stripe reported a dispute.'])->save();
    $staff = fn (string $role = 'billing') => ordStaff($role)['h'];

    $list = $this->getJson(api('staff/payments?review=1'), $staff())->assertOk();
    expect($list->json('meta.summary.needs_review'))->toBe(1)->and($list->json('data.0.id'))->toBe($p->id)->and($list->json('data.0.amount'))->toBe('1667.50');
    $this->getJson(api('staff/payments?gateway=aamarpay'), $staff())->assertOk()->assertJsonCount(0, 'data');
    $this->getJson(api("staff/payments/{$p->id}"), $staff())->assertOk()->assertJsonPath('data.payment.reference', $p->reference)->assertJsonPath('data.gateway.refunds_by_api', true)
        ->assertJsonMissingPath('data.payment.provider_ids.return_base');

    $this->postJson(api("staff/payments/{$p->id}/review/clear"), ['note' => 'x'], $staff())->assertStatus(422);
    $this->postJson(api("staff/payments/{$p->id}/review/clear"), ['note' => 'Dispute closed in our favour at Stripe.'], $staff())->assertOk()->assertJsonPath('data.payment.needs_review', false);
    $this->postJson(api("staff/payments/{$p->id}/review/clear"), ['note' => 'Again please.'], $staff())->assertStatus(409);

    gwFake(['api.stripe.com/v1/checkout/sessions/cs_1*' => Http::response(['status' => 'open'], 500)]);
    $this->postJson(api("staff/payments/{$p->id}/recheck"), [], $staff())->assertStatus(502);
    $this->getJson(api('staff/payments'), ordH($this->c))->assertStatus(403); // customers cannot reach it
});

it('lists provider notifications for staff, problems first on request', function () {
    gwEnable('stripe', ['secret_key' => 'sk_test_abc', 'webhook_secret' => 'whsec_test']);
    stripeEvent(['id' => 'evt_ok', 'type' => 'invoice.created', 'livemode' => false, 'data' => ['object' => []]])->assertOk();
    stripeEvent(['id' => 'evt_bad', 'type' => 'invoice.created', 'livemode' => false, 'data' => ['object' => []]], tamper: true)->assertStatus(400);
    $all = $this->getJson(api('staff/payments/events'), ordStaff('billing')['h'])->assertOk();
    expect($all->json('data'))->toHaveCount(2);
    $problems = $this->getJson(api('staff/payments/events?problems=1'), ordStaff('billing')['h'])->assertOk();
    expect($problems->json('data'))->toHaveCount(1)->and($problems->json('data.0.event_id'))->toBe('evt_bad')->and($problems->json('data.0.signature_valid'))->toBeFalse();
});

it('shows the customer their payment history without provider internals', function () {
    $p = paidThroughStripe();
    $res = $this->getJson(api('organizations/'.$this->c['org']->id.'/billing/payments'), ordH($this->c))->assertOk();
    expect($res->json('data.0.id'))->toBe($p->id)->and($res->json('data.0.status'))->toBe('succeeded')->and($res->getContent())->not->toContain('return_base')->and($res->getContent())->not->toContain('sk_test');
    $other = ordCustomer();
    expect($this->getJson(api('organizations/'.$other['org']->id.'/billing/payments'), ordH($other))->assertOk()->json('data'))->toBe([]);
});

// ---- extensibility ----------------------------------------------------------------------------------------

it('runs a brand-new gateway without any change to the billing engine', function () {
    config(['nelsis.payments.drivers' => ['acme' => AcmePayDriver::class]]);
    PaymentGateway::query()->create(['code' => 'acmepay', 'name' => 'AcmePay', 'driver' => 'acme', 'enabled' => true, 'test_mode' => true, 'currencies' => ['BDT'], 'sort' => 99, 'config' => ['sandbox' => ['token' => 't']]]);
    $start = ordPay($this->c, $this->order, 'acmepay')->assertOk()->json('data');
    expect($start['next']['url'])->toBe('https://acme.test/pay/1');
    $p = Payment::query()->findOrFail($start['payment']['id']);
    ordCheck($this->c, $this->order, $p->id)->assertOk()->assertJsonPath('data.payment.status', 'succeeded');
    expect(Order::query()->find($this->order)->status)->toBe('provisioning')->and(DB::table('ledger_transactions')->where('idempotency_key', 'payment.received:'.$p->id)->count())->toBe(1);
});

final class AcmePayDriver implements GatewayDriver
{
    public function ready(PaymentGateway $gateway): bool
    {
        return true;
    }

    public function start(Payment $payment, PaymentGateway $gateway, array $ctx): array
    {
        return ['type' => 'redirect', 'url' => 'https://acme.test/pay/1'];
    }

    public function verify(Payment $payment, PaymentGateway $gateway, array $params): array
    {
        return ['status' => 'succeeded', 'txn_id' => 'ACME-1', 'currency' => $payment->currency, 'amount_minor' => 166750];
    }

    public function notification(Request $request, PaymentGateway $gateway): array
    {
        return ['event_id' => '', 'signature_valid' => false, 'reference' => null, 'params' => []];
    }
}

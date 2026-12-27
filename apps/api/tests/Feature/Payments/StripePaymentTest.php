<?php

declare(strict_types=1);

use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Gateways\StripeGateway;
use App\Modules\Payments\Models\GatewayWebhookEvent;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\GatewayRegistry;
use Database\Seeders\DemoContentSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    $this->seed(DemoContentSeeder::class);
    config(['nelsis.portal_url' => 'http://localhost:3000']);
    gwNoLimits();
    $this->gateway = gwEnable('stripe', ['secret_key' => 'sk_test_abc', 'webhook_secret' => 'whsec_test'], ['currencies' => ['BDT', 'USD']]);
    $this->c = ordCustomer();
    $this->order = ordPlace($this->c)->assertCreated()->json('data.id');
});

function stripeSession(Payment $p, array $over = []): array
{
    return array_replace_recursive(['id' => 'cs_test_1', 'status' => 'complete', 'payment_status' => 'paid', 'livemode' => false, 'client_reference_id' => $p->reference,
        'amount_total' => 166750, 'currency' => 'bdt', 'payment_intent' => ['id' => 'pi_test_1', 'status' => 'succeeded']], $over);
}

function stripeStart(): array
{
    gwFake(['api.stripe.com/v1/checkout/sessions' => Http::response(['id' => 'cs_test_1', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_1'])]);
    $r = ordPay(test()->c, test()->order, 'stripe')->assertOk()->json('data');

    return [$r, Payment::query()->findOrFail($r['payment']['id'])];
}

it('opens a hosted Checkout Session and never sends or stores card data', function () {
    [$r, $p] = stripeStart();
    expect($r['next']['url'])->toBe('https://checkout.stripe.com/c/pay/cs_test_1')->and($p->livemode)->toBeFalse()->and($p->provider_data['stripe_session_id'])->toBe('cs_test_1')
        ->and($r['payment'])->not->toHaveKey('provider_data');
    Http::assertSent(fn ($req) => str_contains($req->url(), '/v1/checkout/sessions') && $req->hasHeader('Idempotency-Key') && $req->hasHeader('Authorization', 'Bearer sk_test_abc')
        && $req['client_reference_id'] === $p->reference && $req['line_items'][0]['price_data']['unit_amount'] === 166750 && ! isset($req['card']) && $req['mode'] === 'payment');
});

it('trusts only the Session read back from Stripe, not the browser return', function () {
    [$r, $p] = stripeStart();
    gwFake(['api.stripe.com/v1/checkout/sessions/cs_test_1*' => Http::response(stripeSession($p, ['status' => 'open', 'payment_status' => 'unpaid', 'payment_intent' => null]))]);
    ordCheck($this->c, $this->order, $p->id, ['status' => 'complete', 'payment_status' => 'paid'])->assertOk()->assertJsonPath('data.payment.status', 'pending');
    expect(Order::query()->find($this->order)->status)->toBe('awaiting_payment');

    gwFake(['api.stripe.com/v1/checkout/sessions/cs_test_1*' => Http::response(stripeSession($p))]);
    ordCheck($this->c, $this->order, $p->id)->assertOk()->assertJsonPath('data.payment.status', 'succeeded');
    $p->refresh();
    expect($p->gateway_txn_id)->toBe('pi_test_1')->and($p->verification_method)->toBe('gateway_api')->and(Order::query()->find($this->order)->status)->toBe('provisioning')
        ->and($this->gateway->refresh()->integration_verified_at)->not->toBeNull();
});

it('flags a payment whose amount or currency differs from what we asked for', function () {
    [$r, $p] = stripeStart();
    gwFake(['api.stripe.com/v1/checkout/sessions/cs_test_1*' => Http::response(stripeSession($p, ['amount_total' => 100]))]);
    ordCheck($this->c, $this->order, $p->id)->assertOk();
    $p->refresh();
    expect($p->status)->not->toBe('succeeded')->and($p->needs_review)->toBeTrue()->and(Order::query()->find($this->order)->status)->toBe('awaiting_payment');
});

it('flags a live-mode payment reported to a sandbox gateway and never confirms it', function () {
    [$r, $p] = stripeStart();
    gwFake(['api.stripe.com/v1/checkout/sessions/cs_test_1*' => Http::response(stripeSession($p, ['livemode' => true]))]);
    ordCheck($this->c, $this->order, $p->id)->assertOk();
    expect($p->refresh()->status)->not->toBe('succeeded')->and($p->needs_review)->toBeTrue();
});

it('reports a declined payment as failed and an expired session as cancelled', function () {
    [$r, $p] = stripeStart();
    gwFake(['api.stripe.com/v1/checkout/sessions/cs_test_1*' => Http::response(stripeSession($p, ['payment_status' => 'unpaid', 'payment_intent' => ['status' => 'requires_payment_method', 'last_payment_error' => ['message' => 'Your card was declined.']]]))]);
    ordCheck($this->c, $this->order, $p->id)->assertOk()->assertJsonPath('data.payment.status', 'failed');
    expect($p->refresh()->failure_reason)->toContain('declined');

    [$r2, $p2] = stripeStart();
    gwFake(['api.stripe.com/v1/checkout/sessions/cs_test_1*' => Http::response(stripeSession($p2, ['status' => 'expired', 'payment_status' => 'unpaid', 'payment_intent' => null]))]);
    ordCheck($this->c, $this->order, $p2->id)->assertOk();
    expect($p2->refresh()->status)->toBe('cancelled');
});

it('keeps the payment pending when Stripe cannot be reached instead of failing it', function () {
    [$r, $p] = stripeStart();
    gwFake(['api.stripe.com/*' => Http::response('', 503)]);
    ordCheck($this->c, $this->order, $p->id)->assertOk();
    expect($p->refresh()->status)->toBe('pending');
});

it('confirms through a correctly signed webhook once, and ignores the duplicate', function () {
    [$r, $p] = stripeStart();
    gwFake(['api.stripe.com/v1/checkout/sessions/cs_test_1*' => Http::response(stripeSession($p))]);
    $event = ['id' => 'evt_1', 'type' => 'checkout.session.completed', 'livemode' => false, 'data' => ['object' => ['client_reference_id' => $p->reference]]];
    stripeEvent($event)->assertOk()->assertJsonPath('data.status', 'succeeded');
    stripeEvent($event)->assertOk()->assertJsonPath('data.duplicate', true);
    expect($p->refresh()->verification_method)->toBe('webhook')->and(DB::table('payment_allocations')->count())->toBe(1)->and(DB::table('provisioning_jobs')->where('action', 'create')->count())->toBe(1)
        ->and(GatewayWebhookEvent::query()->where('event_id', 'evt_1')->count())->toBe(1)->and(GatewayWebhookEvent::query()->first()->payment_id)->toBe($p->id);
});

it('rejects tampered, stale, unsigned and wrong-mode webhooks without touching the payment', function () {
    [$r, $p] = stripeStart();
    gwFake(['api.stripe.com/v1/checkout/sessions/cs_test_1*' => Http::response(stripeSession($p))]);
    $event = fn (string $id, bool $live = false) => ['id' => $id, 'type' => 'checkout.session.completed', 'livemode' => $live, 'data' => ['object' => ['client_reference_id' => $p->reference]]];
    stripeEvent($event('evt_a'), tamper: true)->assertStatus(400);
    stripeEvent($event('evt_b'), timestamp: time() - 3600)->assertStatus(400);
    stripeEvent($event('evt_c'), secret: 'whsec_other')->assertStatus(400);
    stripeEvent($event('evt_d', true))->assertStatus(400);
    $this->call('POST', api('payments/notifications/stripe'), [], [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode($event('evt_e')))->assertStatus(400);
    expect($p->refresh()->status)->toBe('pending')->and(GatewayWebhookEvent::query()->where('signature_valid', true)->count())->toBe(0);
});

it('checks Stripe’s signature scheme: several v1 values, a missing secret, and a malformed header', function () {
    $g = new StripeGateway;
    $body = '{"id":"evt"}';
    $sig = hash_hmac('sha256', '1000.'.$body, 'whsec_x');
    expect($g->signatureValid($body, "t=1000,v1=deadbeef,v1={$sig}", 'whsec_x', 1100))->toBeTrue()
        ->and($g->signatureValid($body, "t=1000,v1={$sig}", 'whsec_x', 1000 + 301))->toBeFalse()
        ->and($g->signatureValid($body, "t=1000,v1={$sig}", '', 1000))->toBeFalse()
        ->and($g->signatureValid($body, "v1={$sig}", 'whsec_x', 1000))->toBeFalse()
        ->and($g->signatureValid($body, 't=abc,v1='.$sig, 'whsec_x', 1000))->toBeFalse();
});

it('flags a dispute for staff review and ignores our own refund events', function () {
    [$r, $p] = stripeStart();
    gwFake(['api.stripe.com/v1/checkout/sessions/cs_test_1*' => Http::response(stripeSession($p))]);
    ordCheck($this->c, $this->order, $p->id)->assertOk();
    stripeEvent(['id' => 'evt_dp', 'type' => 'charge.dispute.created', 'livemode' => false, 'data' => ['object' => ['payment_intent' => 'pi_test_1', 'reason' => 'fraudulent']]])->assertOk()->assertJsonPath('data.status', 'flagged');
    expect($p->refresh()->needs_review)->toBeTrue();
    stripeEvent(['id' => 'evt_rf', 'type' => 'charge.refunded', 'livemode' => false, 'data' => ['object' => ['payment_intent' => 'pi_test_1']]])->assertOk()->assertJsonPath('data.status', 'ignored');
});

it('refuses a live key on a sandbox gateway and a sandbox key on a live one', function () {
    $g = $this->gateway;
    $g->forceFill(['config' => ['sandbox' => ['secret_key' => 'sk_live_zzz']]])->save();
    expect(app(GatewayRegistry::class)->driver($g->refresh())->ready($g))->toBeFalse();
    $g->forceFill(['config' => ['sandbox' => ['secret_key' => 'rk_test_zzz']]])->save();
    expect(app(GatewayRegistry::class)->driver($g->refresh())->ready($g))->toBeTrue();
});

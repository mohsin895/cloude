<?php

declare(strict_types=1);

use App\Modules\Billing\Models\BillingEntity;
use App\Modules\Orders\Models\Order;
use Database\Seeders\DemoContentSeeder;
use Illuminate\Cache\RateLimiting\Limit;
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
});

it('keeps a guest cart by token and prices every item from the database', function () {
    $res = $this->postJson(api('cart/items'), ordVps(['unit_price' => 1]), ORD_SITE)->assertCreated();
    $token = $res->json('meta.cart_token');
    expect($token)->toHaveLength(48)
        ->and($res->json('data.items.0.totals.due_today_minor'))->toBe(145000) // ৳1,450, no tax until the country is known
        ->and($res->json('data.items.0.warnings'))->toContain('Tax is calculated from your billing address at checkout.');

    $h = ORD_SITE + ['X-Cart-Token' => $token];
    $this->patchJson(api('cart'), ['country' => 'BD'], $h)->assertOk()->assertJsonPath('data.totals.due_today_minor', 166750); // + 15% demo VAT
    $this->getJson(api('cart'), ORD_SITE)->assertOk()->assertJsonPath('data.count', 0); // no token, no cart

    // A price change in the catalogue shows up on the next read: nothing is frozen in the cart.
    DB::table('plan_prices')->where(['plan_id' => ordPlan('vps', 'vps-2'), 'cycle' => 'monthly', 'currency' => 'BDT'])->whereNull('pricing_region_id')->update(['amount' => '1500']);
    $this->getJson(api('cart'), $h)->assertJsonPath('data.items.0.totals.due_today_minor', 172500);

    $item = $this->getJson(api('cart'), $h)->json('data.items.0.id');
    $this->patchJson(api("cart/items/{$item}"), ['quantity' => 2, 'cycle' => 'annual'], $h)->assertOk()->assertJsonPath('data.items.0.quantity', 2);
    $this->deleteJson(api("cart/items/{$item}"), [], $h)->assertOk()->assertJsonPath('data.count', 0);
    $this->deleteJson(api('cart/items/'.strtolower((string) Str::ulid())), [], $h)->assertNotFound();
});

it('refuses items that cannot be ordered and explains why', function () {
    $this->postJson(api('cart/items'), ordVps(['config' => []]), ORD_SITE)->assertStatus(422)->assertJsonPath('code', 'cart.item_invalid')
        ->assertJsonPath('detail', 'Choose a data-centre location.');
    $this->postJson(api('cart/items'), ['kind' => 'service', 'plan_id' => ordPlan('gpu', 'gpu-8x'), 'cycle' => 'monthly', 'config' => ['location' => 'fra']], ORD_SITE)
        ->assertStatus(422)->assertJsonPath('issues.0.code', 'plan.quote_only');
    $this->postJson(api('cart/items'), ['kind' => 'service', 'plan_id' => ordPlan('shared-hosting', 'plus'), 'cycle' => 'monthly', 'config' => ['location' => 'sin']], ORD_SITE)
        ->assertStatus(422)->assertJsonPath('issues.0.code', 'domain.required');
    $this->postJson(api('cart/items'), ['kind' => 'domain_register', 'domain' => 'not a domain', 'years' => 1], ORD_SITE)->assertStatus(422)->assertJsonPath('issues.0.code', 'domain.invalid');
    $this->postJson(api('cart/items'), ['kind' => 'domain_register', 'domain' => 'example.zzz', 'years' => 1], ORD_SITE)->assertStatus(422)->assertJsonPath('issues.0.code', 'domain.tld_unsupported');
});

it('prices domains from TLD prices and holds a cart of several services', function () {
    $res = $this->postJson(api('cart/items'), ['kind' => 'domain_register', 'domain' => 'Rahman-Traders.com', 'years' => 2], ORD_SITE)->assertCreated();
    $h = ORD_SITE + ['X-Cart-Token' => $res->json('meta.cart_token')];
    // 2 years: first year at the register price (৳1,450) + one renewal year (৳1,650).
    expect($res->json('data.items.0.domain'))->toBe('rahman-traders.com')->and($res->json('data.items.0.totals.due_today_minor'))->toBe(310000)
        ->and($res->json('data.items.0.totals.renewal_minor'))->toBe(165000)
        ->and(implode(' ', $res->json('data.items.0.warnings')))->toContain('confirmed with the registry after payment');

    $this->postJson(api('cart/items'), ['kind' => 'domain_register', 'domain' => 'rahman-traders.com', 'years' => 1], $h)->assertStatus(422)->assertJsonPath('code', 'cart.duplicate_domain');
    $this->postJson(api('cart/items'), ['kind' => 'service', 'plan_id' => ordPlan('shared-hosting', 'plus'), 'cycle' => 'annual', 'domain' => 'rahman-traders.com', 'config' => ['location' => 'sin']], $h)->assertCreated();
    $this->postJson(api('cart/items'), ordVps(['quantity' => 2]), $h)->assertCreated();
    $cart = $this->patchJson(api('cart'), ['country' => 'BD'], $h)->json('data');
    expect($cart['count'])->toBe(3)->and($cart['checkout_ready'])->toBeTrue()
        ->and($cart['totals']['due_today_minor'])->toBe(array_sum(array_map(fn ($i) => $i['totals']['due_today_minor'], $cart['items'])));

    // Switching currency re-prices everything in USD.
    $usd = $this->patchJson(api('cart'), ['currency' => 'USD'], $h)->json('data');
    expect($usd['currency'])->toBe('USD')->and($usd['items'][0]['lines'][0]['recurring_minor'])->toBe(1189 + 1352);
    $this->patchJson(api('cart'), ['currency' => 'EUR'], $h)->assertStatus(422)->assertJsonPath('code', 'currency.unsupported');
});

it('applies one promotion code across the cart and says when it does not apply', function () {
    $h = ORD_SITE + ['X-Cart-Token' => $this->postJson(api('cart/items'), ordVps(), ORD_SITE)->json('meta.cart_token')];
    $cart = $this->patchJson(api('cart'), ['coupon_code' => 'bdt500'], $h)->json('data');
    expect($cart['coupon'])->toMatchArray(['code' => 'BDT500', 'applied' => true])->and($cart['totals']['discount_minor'])->toBe(50000);

    $cart = $this->patchJson(api('cart'), ['coupon_code' => 'NOPE'], $h)->json('data');
    expect($cart['coupon']['applied'])->toBeFalse()->and($cart['coupon']['message'])->toBe('That promotion code is not valid.')->and($cart['checkout_ready'])->toBeTrue();
});

it('merges a guest cart into the customer cart after sign-in', function () {
    $c = ordCustomer();
    $this->postJson(api('cart/items'), ordVps(), ordH($c))->assertCreated(); // already in the account cart
    $guest = $this->postJson(api('cart/items'), ordVps(), ordGuest())->json('meta.cart_token');
    $this->postJson(api('cart/items'), ['kind' => 'domain_register', 'domain' => 'merge-me.com', 'years' => 1], ordGuest(['X-Cart-Token' => $guest]))->assertCreated();

    $merged = $this->postJson(api('cart/claim'), [], ordH($c, ['X-Cart-Token' => $guest]))->assertOk()->json('data');
    expect($merged['count'])->toBe(2) // the identical VPS is kept once
        ->and(collect($merged['items'])->pluck('kind')->sort()->values()->all())->toBe(['domain_register', 'service']);
    $this->getJson(api('cart'), ordGuest(['X-Cart-Token' => $guest]))->assertJsonPath('data.count', 0);
});

it('places an order with its invoice, ledger entries and history', function () {
    $c = ordCustomer();
    $res = ordPlace($c)->assertCreated();
    $order = Order::query()->findOrFail($res->json('data.id'));

    expect($res->json('data'))->toMatchArray(['status' => 'pending', 'currency' => 'BDT', 'total_minor' => 166750, 'tax_minor' => 21750, 'can_pay' => true])
        ->and($res->json('data.number'))->toMatch('/^ORD-\d{6}-[A-Z0-9]{5}$/')
        ->and($res->json('data.items.0.description'))->toBe('VPS Hosting — VPS 2')
        ->and($res->json('data.terms.version'))->toBe('1')
        ->and($order->billing_address['country'])->toBe('BD')
        ->and($order->payment_due_at->diffInHours(now(), true))->toBeGreaterThan(71);

    $invoice = DB::table('invoices')->where('order_id', $order->id)->first();
    expect($invoice->status)->toBe('unpaid')->and($invoice->number)->toStartWith('DEV-')->and((string) $invoice->total)->toBe('1667.5000');
    $entries = DB::table('ledger_entries as e')->join('ledger_transactions as t', 't.id', '=', 'e.ledger_transaction_id')->join('ledger_accounts as a', 'a.id', '=', 'e.ledger_account_id')
        ->where('t.idempotency_key', 'invoice.issued:'.$invoice->id)->selectRaw('a.code, (e.debit + e.credit)::text as amount')->pluck('amount', 'code')->all();
    ksort($entries);
    expect($entries)->toBe(['1100' => '1667.5000', '2200' => '217.5000', '4000' => '1450.0000']);
    expect(DB::table('order_status_history')->where('order_id', $order->id)->value('to_status'))->toBe('pending')
        ->and(DB::table('carts')->where('id', $order->cart_id)->value('status'))->toBe('converted')
        ->and(DB::table('organizations')->where('id', $c['org']->id)->value('tax_id'))->toBe('BIN-123');
});

it('creates exactly one order for duplicate and concurrent checkout requests', function () {
    $c = ordCustomer();
    $key = Str::random(32);
    $first = ordPlace($c, key: $key)->assertCreated();
    $body = ordCheckoutBody(166750);

    // Same key, same body: the stored response is replayed.
    $replay = $this->postJson(api("organizations/{$c['org']->id}/checkout"), $body, ordH($c, ['Idempotency-Key' => $key]))->assertCreated();
    expect($replay->headers->get('Idempotent-Replayed'))->toBe('true')->and($replay->json('data.id'))->toBe($first->json('data.id'));

    // Same key, different body: refused.
    $this->postJson(api("organizations/{$c['org']->id}/checkout"), ordCheckoutBody(1), ordH($c, ['Idempotency-Key' => $key]))->assertStatus(422)->assertJsonPath('code', 'idempotency.key_reused');

    // A second tab with a new key submits the same cart: the existing order comes back.
    $again = $this->postJson(api("organizations/{$c['org']->id}/checkout"), $body, ordH($c, ['Idempotency-Key' => Str::random(32)]))->assertOk();
    expect($again->json('meta.duplicate'))->toBeTrue()->and($again->json('data.id'))->toBe($first->json('data.id'))
        ->and(Order::query()->where('organization_id', $c['org']->id)->count())->toBe(1)
        ->and(DB::table('invoices')->count())->toBe(1);

    $this->postJson(api("organizations/{$c['org']->id}/checkout"), $body, ordH($c))->assertStatus(428)->assertJsonPath('code', 'idempotency.key_required');
});

it('refuses checkout when the total changed, details are missing or the customer may not order', function () {
    $c = ordCustomer();
    $this->postJson(api('cart/items'), ordVps(), ordH($c))->assertCreated();
    $url = api("organizations/{$c['org']->id}/checkout");
    $key = fn () => ['Idempotency-Key' => Str::random(32)];

    $this->postJson($url, ordCheckoutBody(145000), ordH($c, $key()))->assertStatus(409)->assertJsonPath('code', 'checkout.price_changed')
        ->assertJsonPath('totals.due_today_minor', 166750);
    $this->postJson($url, ordCheckoutBody(166750, ['accept_terms' => false]), ordH($c, $key()))->assertStatus(422)->assertJsonValidationErrors(['accept_terms']);
    DB::table('countries')->where('code', 'KP')->update(['sanctioned' => true]); // the compliance list is staff data
    $this->postJson($url, ordCheckoutBody(166750, ['billing_address' => ['country' => 'KP']]), ordH($c, $key()))->assertStatus(422)->assertJsonValidationErrors(['billing_address.country']);
    $this->postJson($url, ordCheckoutBody(166750, ['payment_method' => 'sslcommerz']), ordH($c, $key()))->assertStatus(422)->assertJsonPath('code', 'checkout.payment_method');

    $technical = $this->addMember($c['org'], 'billing');
    $technical->forceFill(['email_verified_at' => now()])->save();
    $this->postJson($url, ordCheckoutBody(166750), $this->bearer($this->signIn($technical), ORD_SITE + $key()))->assertForbidden();
    [$stranger] = $this->owner();
    $this->postJson($url, ordCheckoutBody(166750), $this->bearer($this->signIn($stranger), ORD_SITE + $key()))->assertNotFound();

    $c['user']->forceFill(['email_verified_at' => null])->save();
    $this->postJson($url, ordCheckoutBody(166750), ordH($c, $key()))->assertForbidden()->assertJsonPath('code', 'checkout.email_unverified');
    $c['user']->forceFill(['email_verified_at' => now()])->save();

    BillingEntity::query()->where('invoice_prefix', 'DEV')->update(['active' => false]);
    $this->postJson($url, ordCheckoutBody(166750), ordH($c, $key()))->assertStatus(503)->assertJsonPath('code', 'billing.not_configured');
    expect(Order::query()->count())->toBe(0);
});

it('holds capacity for unpaid orders so the last slot cannot be sold twice', function () {
    $sin = DB::table('locations')->where('code', 'sin')->value('id');
    DB::table('capacity_pools')->where(['location_id' => $sin, 'resource' => 'vcpu'])->update(['total_units' => 18, 'reserved_units' => 16]); // room for one VPS-2
    $a = ordCustomer();
    ordPlace($a)->assertCreated();

    $b = ordCustomer();
    $this->postJson(api('cart/items'), ordVps(), ordH($b))->assertStatus(422)->assertJsonPath('issues.0.code', 'capacity.insufficient');
});

it('records promotion redemptions per order and enforces per-customer limits', function () {
    $c = ordCustomer();
    $this->postJson(api('cart/items'), ordVps(), ordH($c))->assertCreated();
    $this->patchJson(api('cart'), ['coupon_code' => 'WELCOME10', 'country' => 'BD'], ordH($c))->assertJsonPath('data.coupon.applied', true);
    $total = (int) $this->getJson(api('cart'), ordH($c))->json('data.totals.due_today_minor');
    $order = $this->postJson(api("organizations/{$c['org']->id}/checkout"), ordCheckoutBody($total), ordH($c, ['Idempotency-Key' => Str::random(32)]))->assertCreated();
    expect($order->json('data.coupon_code'))->toBe('WELCOME10')->and(DB::table('coupon_redemptions')->where('order_id', $order->json('data.id'))->count())->toBe(1);

    $this->postJson(api('cart/items'), ordVps(), ordH($c))->assertCreated();
    $again = $this->patchJson(api('cart'), ['coupon_code' => 'WELCOME10'], ordH($c))->json('data.coupon');
    expect($again['applied'])->toBeFalse();
});

it('gives the checkout page payment methods, saved details and the terms', function () {
    $c = ordCustomer();
    $this->postJson(api('cart/items'), ordVps(), ordH($c))->assertCreated();
    $data = $this->getJson(api("organizations/{$c['org']->id}/checkout?country=BD"), ordH($c))->assertOk()->json('data');
    expect(collect($data['payment_methods'])->pluck('code')->all())->toBe(['sandbox', 'wallet', 'bank-transfer']) // SSLCommerz is off until configured
        ->and($data['cart']['totals']['due_today_minor'])->toBe(166750)
        ->and($data['contact']['email'])->toBe($c['user']->email)
        ->and($data['terms'])->toMatchArray(['version' => '1', 'url' => '/legal/terms-of-service']);
});

it('keeps payment credentials write-only and refuses to enable unconfigured methods', function () {
    $admin = ordStaff('super-admin');
    $this->patchJson(api('staff/payment-gateways/sslcommerz'), ['enabled' => true], $admin['h'])->assertStatus(422)->assertJsonPath('code', 'payments.not_configured');
    $row = $this->patchJson(api('staff/payment-gateways/sslcommerz'), ['enabled' => true, 'credentials' => ['store_id' => 'nelsis_live', 'store_password' => 's3cret']], ordStaff('super-admin')['h'])
        ->assertOk()->json('data');
    expect($row['credentials'])->toBe(['store_id' => true, 'store_password' => true])->and(json_encode($row))->not->toContain('s3cret')
        ->and(DB::table('payment_gateways')->where('code', 'sslcommerz')->value('config'))->not->toContain('s3cret'); // encrypted at rest
    $this->getJson(api('staff/payment-gateways'), ordStaff('billing')['h'])->assertForbidden();
});

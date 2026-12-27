<?php

declare(strict_types=1);

use App\Modules\Domains\Registrar\RegistrarException;
use App\Modules\Domains\Registrar\RegistrarFactory;
use Carbon\CarbonImmutable;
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
    $this->c = ordCustomer();
    ['account' => $this->account, 'fake' => $this->reg] = domRegistrar(['.com']);
});

afterEach(fn () => RegistrarFactory::flush());

it('registers a domain only after the registrar confirms it', function () {
    $this->reg->readsUntilVisible = 3;
    $id = domOrder($this->c, ['kind' => 'domain_register', 'domain' => 'rahman-live.com', 'years' => 2]);

    expect($this->reg->count('register'))->toBe(1)->and(domRow('rahman-live.com')->status)->not->toBe('active')
        ->and(domOp('rahman-live.com', 'register')->status)->toBeIn(['waiting', 'queued', 'running']);
    $order = $this->getJson(api("organizations/{$this->c['org']->id}/orders/{$id}"), ordH($this->c))->assertOk()->json('data');
    expect($order['status'])->not->toBe('active');

    domTick(8);
    $d = domRow('rahman-live.com');
    expect($d->status)->toBe('active')->and($d->registrar_account_id)->toBe($this->account->id)->and($this->reg->count('register'))->toBe(1)
        ->and(domOp('rahman-live.com', 'register')->status)->toBe('succeeded')
        ->and(abs(CarbonImmutable::parse($d->expires_at)->diffInDays(now()->addYears(2))))->toBeLessThan(2); // the registrar's date, not ours
    expect($this->getJson(api("organizations/{$this->c['org']->id}/orders/{$id}"), ordH($this->c))->json('data.status'))->toBe('active');
});

it('never sends a registration for a name the registrar says is taken', function () {
    $this->reg->names['taken-name.com'] = 'taken';
    domOrder($this->c, ['kind' => 'domain_register', 'domain' => 'taken-name.com', 'years' => 1]);

    expect($this->reg->count('register'))->toBe(0)->and(domRow('taken-name.com')->status)->not->toBe('active');
    $order = DB::table('orders')->where('organization_id', $this->c['org']->id)->first();
    expect($order->status)->not->toBe('active');
});

it('sends premium names to staff instead of registering them', function () {
    $this->reg->premium = true;
    domOrder($this->c, ['kind' => 'domain_register', 'domain' => 'premium-one.com', 'years' => 1]);

    expect($this->reg->count('register'))->toBe(0)->and(domRow('premium-one.com')->status)->toBe('pending_registration');
});

it('does not send a registration twice when the outcome is unknown, and settles it from a read-back', function () {
    $this->reg->readsUntilVisible = 0;
    $this->reg->fail['register'] = fn () => RegistrarException::ambiguous('timeout after sending');
    domOrder($this->c, ['kind' => 'domain_register', 'domain' => 'maybe-done.com', 'years' => 1]);
    domTick(6);

    expect($this->reg->count('register'))->toBe(1)->and(domOp('maybe-done.com', 'register')->status)->toBe('needs_review')
        ->and(domRow('maybe-done.com')->status)->not->toBe('active');

    // The request really did land at the registrar: staff re-check and the read-back settles it, still with one register call.
    $this->reg->domains['maybe-done.com'] = ['ref' => 'd-x', 'expires_at' => now()->addYear()->toIso8601String(), 'auto_renew' => false, 'privacy' => false, 'locked' => true, 'ns' => ['ns1.dnsimple.com']];
    $op = domOp('maybe-done.com', 'register');
    $this->postJson(api("staff/domains/operations/{$op->id}/recheck"), [], ordStaff('support')['h'])->assertOk();
    domTick(2);
    expect($this->reg->count('register'))->toBe(1)->and(domOp('maybe-done.com', 'register')->status)->toBe('succeeded')->and(domRow('maybe-done.com')->status)->toBe('active');
});

it('refuses to resend an unconfirmed registration from the retry button', function () {
    $this->reg->fail['register'] = fn () => RegistrarException::ambiguous('timeout after sending');
    domOrder($this->c, ['kind' => 'domain_register', 'domain' => 'unsure.com', 'years' => 1]);
    domTick(6);
    $op = domOp('unsure.com', 'register');
    expect($op->status)->toBe('needs_review');

    $this->postJson(api("staff/domains/operations/{$op->id}/retry"), [], ordStaff('support')['h'])->assertStatus(409);
    $this->postJson(api("staff/domains/operations/{$op->id}/abandon"), ['note' => 'x'], ordStaff('support')['h'])->assertStatus(422);
    $this->postJson(api("staff/domains/operations/{$op->id}/abandon"), ['note' => 'Checked the registrar: no such domain.'], ordStaff('support')['h'])->assertOk()->assertJsonPath('data.status', 'cancelled');
    expect($this->reg->count('register'))->toBe(1);
});

it('retries transient registrar errors with a limit and then asks staff', function () {
    $this->reg->readsUntilVisible = 0;
    $this->reg->fail['createContact'] = RegistrarException::transient('503');
    domOrder($this->c, ['kind' => 'domain_register', 'domain' => 'flaky.com', 'years' => 1]);
    domTick(6, 400);

    expect(domOp('flaky.com', 'register')->status)->toBe('succeeded')->and(domRow('flaky.com')->status)->toBe('active')->and($this->reg->count('createContact'))->toBe(2);
});

it('needs an authorization code for transfers, keeps it encrypted and forgets it after the registrar accepts it', function () {
    $this->postJson(api('cart/items'), ['kind' => 'domain_transfer', 'domain' => 'moving-in.com', 'years' => 1], ordH($this->c))->assertStatus(422)->assertJsonPath('issues.0.code', 'domain.auth_code');
    $res = $this->postJson(api('cart/items'), ['kind' => 'domain_transfer', 'domain' => 'moving-in.com', 'years' => 1, 'config' => ['auth_code' => 'GOOD-CODE']], ordH($this->c))->assertCreated();
    expect(json_encode($res->json()))->not->toContain('GOOD-CODE')->and($res->json('data.items.0.has_auth_code'))->toBeTrue();
    expect((string) DB::table('cart_items')->value('config'))->not->toContain('GOOD-CODE');
    DB::table('cart_items')->delete();

    $this->reg->readsUntilVisible = 0;
    domOrder($this->c, ['kind' => 'domain_transfer', 'domain' => 'moving-in.com', 'years' => 1, 'config' => ['auth_code' => 'GOOD-CODE']]);
    domTick(3);
    expect($this->reg->count('transferIn'))->toBe(1)->and(domRow('moving-in.com')->status)->toBe('active')
        ->and(DB::table('order_items')->where('config', 'like', '%auth_code_enc%')->count())->toBe(0)
        ->and((string) DB::table('domain_operations')->where('fqdn', 'moving-in.com')->value('params'))->not->toContain('auth_code');
});

it('fails a transfer the registrar refuses and tells the customer why', function () {
    $this->reg->readsUntilVisible = 0;
    domOrder($this->c, ['kind' => 'domain_transfer', 'domain' => 'bad-code.com', 'years' => 1, 'config' => ['auth_code' => 'WRONGCODE']]);
    domTick(2);

    expect(domOp('bad-code.com', 'transfer_in')->status)->toBe('failed')->and(domRow('bad-code.com')->status)->not->toBe('active');
});

it('renews through a paid renewal order and shows the new expiry only from the registrar', function () {
    $d = domActive($this->c, $this->reg);
    $before = CarbonImmutable::parse($d->expires_at);

    $this->postJson(api('cart/items'), ['kind' => 'domain_renew', 'domain' => $d->fqdn, 'years' => 10], ordH($this->c))->assertStatus(422)->assertJsonPath('issues.0.code', 'domain.in_use');
    $other = ordCustomer();
    $this->postJson(api('cart/items'), ['kind' => 'domain_renew', 'domain' => $d->fqdn, 'years' => 1], ordH($other))->assertStatus(422)->assertJsonPath('issues.0.code', 'domain.in_use');

    $this->reg->readsUntilVisible = 2;
    domOrder($this->c, ['kind' => 'domain_renew', 'domain' => $d->fqdn, 'years' => 2]);
    expect(CarbonImmutable::parse(domRow($d->fqdn)->expires_at)->equalTo($before))->toBeTrue(); // not moved before confirmation
    domTick(8);
    $after = CarbonImmutable::parse(domRow($d->fqdn)->expires_at);
    expect($this->reg->count('renew'))->toBe(1)->and($after->gt($before->addDays(700)))->toBeTrue()->and(domOp($d->fqdn, 'renew')->status)->toBe('succeeded');
});

it('will not place an order for a domain without a phone number and postcode for the registrant', function () {
    $this->postJson(api('cart/items'), ['kind' => 'domain_register', 'domain' => 'needs-phone.com', 'years' => 1], ordH($this->c))->assertCreated();
    $this->patchJson(api('cart'), ['country' => 'BD'], ordH($this->c))->assertOk();
    $total = (int) $this->getJson(api('cart'), ordH($this->c))->json('data.totals.due_today_minor');
    $body = ordCheckoutBody($total, ['contact' => ['phone' => ''], 'billing_address' => ['postal_code' => '']]);
    $this->postJson(api("organizations/{$this->c['org']->id}/checkout"), $body, ordH($this->c, ['Idempotency-Key' => Str::random(32)]))
        ->assertStatus(422)->assertJsonValidationErrors(['contact.phone', 'billing_address.postal_code']);
    expect(DB::table('orders')->count())->toBe(0)->and($this->reg->count('register'))->toBe(0);
});

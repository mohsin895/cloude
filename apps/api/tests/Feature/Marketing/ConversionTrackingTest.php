<?php

declare(strict_types=1);

use App\Modules\Administration\Models\Setting;
use App\Modules\Integrations\Models\IntegrationConnection;
use App\Modules\Integrations\Models\IntegrationProvider;
use App\Modules\Integrations\Services\IntegrationLogger;
use App\Modules\Management\Services\SettingsRegistry;
use App\Modules\Marketing\Jobs\SendAdConversion;
use App\Modules\Marketing\Models\AdConversion;
use App\Modules\Marketing\Services\ConversionTracker;
use App\Modules\Orders\Models\Order;
use Database\Seeders\DemoContentSeeder;
use Database\Seeders\IntegrationCatalogSeeder;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Notification::fake();
    $this->seed(DemoContentSeeder::class);
    $this->seed(IntegrationCatalogSeeder::class);
    config(['nelsis.portal_url' => 'http://localhost:3000']);
    foreach (['auth', 'cart', 'checkout', 'payments'] as $limiter) {
        RateLimiter::for($limiter, fn () => Limit::none());
    }
    $this->c = ordCustomer();
});

function trkSetting(string $key, mixed $value): void
{
    Setting::query()->updateOrCreate(['group' => 'tracking', 'key' => $key], ['value' => $value, 'is_secret' => false]);
    Cache::forget('nelsis:settings:tracking');
}

function trkOn(string $env = 'sandbox'): void
{
    trkSetting('enabled', true);
    trkSetting('ga4_id', 'G-ABCDEF1234');
    trkSetting('meta_pixel_id', '123456789012345');
    trkSetting('meta_test_event_code', 'TEST12345');
    foreach (['ga4' => ['api_secret' => 'ga-secret-xyz'], 'meta-ads' => ['access_token' => 'meta-token-abc']] as $slug => $creds) {
        IntegrationConnection::query()->create([
            'provider_id' => IntegrationProvider::query()->where('slug', $slug)->value('id'), 'label' => $slug, 'environment' => $env, 'credentials' => $creds,
            'enabled' => true, 'status' => 'healthy', 'webhook_token' => Str::random(40), 'webhook_secret' => 'whsec_'.Str::random(20),
            'credentials_updated_at' => now(),
        ]);
    }
}

function trkPay(array $c, array $tracking): Order
{
    $id = ordPlace($c, [], ['tracking' => $tracking])->assertCreated()->json('data.id');
    ordSandbox(ordPay($c, $id)->json('data.next.url'), 'approve')->assertOk();

    return Order::query()->findOrFail($id);
}

const TRK_ALL = ['consent' => ['analytics' => true, 'marketing' => true], 'ga_client_id' => '1234567890.1700000000', 'fbp' => 'fb.1.1700000000000.1234567890', 'source_url' => 'https://example.test/checkout'];

it('sends a purchase to GA4 (debug endpoint in sandbox) and Meta (test code) after payment is verified, with hashed identifiers', function () {
    trkOn();
    Http::fake([
        'www.google-analytics.com/*' => Http::response(['validationMessages' => []], 200),
        'graph.facebook.com/*' => Http::response(['events_received' => 1], 200),
    ]);
    $order = trkPay($this->c, TRK_ALL);

    expect(AdConversion::query()->where('order_id', $order->id)->orderBy('destination')->pluck('status', 'destination')->all())->toBe(['ga4' => 'sent', 'meta' => 'sent']);
    Http::assertSent(function (HttpRequest $r) use ($order) {
        if (! str_contains($r->url(), 'google-analytics.com')) {
            return false;
        }
        $b = $r->data();

        return str_contains($r->url(), '/debug/mp/collect') && str_contains($r->url(), 'measurement_id=G-ABCDEF1234')
            && $b['client_id'] === '1234567890.1700000000' && $b['events'][0]['name'] === 'purchase'
            && $b['events'][0]['params']['transaction_id'] === $order->number && $b['events'][0]['params']['currency'] === $order->currency
            && $b['consent']['ad_user_data'] === 'GRANTED' && ! str_contains(json_encode($b), 'karim@example.com');
    });
    Http::assertSent(function (HttpRequest $r) use ($order) {
        if (! str_contains($r->url(), 'graph.facebook.com')) {
            return false;
        }
        $e = $r->data()['data'][0];

        return str_contains($r->url(), '/123456789012345/events') && $r->hasHeader('Authorization', 'Bearer meta-token-abc') && ! str_contains($r->url(), 'meta-token-abc')
            && $e['event_name'] === 'Purchase' && $e['event_id'] === 'purchase_'.$order->id && $e['user_data']['em'] === [hash('sha256', 'karim@example.com')]
            && $e['user_data']['ph'] === [hash('sha256', '8801711000000')] && $r->data()['test_event_code'] === 'TEST12345'
            && ! str_contains(json_encode($r->data()), 'karim@example.com') && ! str_contains(json_encode($r->data()), '+880');
    });
});

it('sends nothing when the visitor declined, and only what each consent allows', function () {
    trkOn();
    Http::fake();
    $order = trkPay($this->c, ['consent' => ['analytics' => false, 'marketing' => false], 'ga_client_id' => '1234567890.1700000000', 'fbp' => 'fb.1.1700000000000.1234567890']);
    expect(AdConversion::query()->where('order_id', $order->id)->count())->toBe(0);
    Http::assertNothingSent();

    $c2 = ordCustomer();
    $second = trkPay($c2, ['consent' => ['analytics' => true, 'marketing' => false], 'ga_client_id' => '1234567890.1700000000', 'fbp' => 'fb.1.1700000000000.1234567890']);
    expect(AdConversion::query()->where('order_id', $second->id)->pluck('destination')->all())->toBe(['ga4']); // analytics only: no Meta
});

it('sends nothing when tracking is off (the default), when nothing was agreed, or when no connection is enabled', function () {
    Http::fake();
    $a = trkPay($this->c, TRK_ALL);                       // tracking switched off
    expect(AdConversion::query()->where('order_id', $a->id)->count())->toBe(0);
    trkSetting('enabled', true);
    trkSetting('ga4_id', 'G-ABCDEF1234');
    $c2 = ordCustomer();
    $b = trkPay($c2, TRK_ALL);                            // switched on but no connection configured
    expect(AdConversion::query()->where('order_id', $b->id)->count())->toBe(0);
    $c3 = ordCustomer();
    $id = ordPlace($c3)->assertCreated()->json('data.id'); // no tracking object at all
    ordSandbox(ordPay($c3, $id)->json('data.next.url'), 'approve')->assertOk();
    expect(AdConversion::query()->where('order_id', $id)->count())->toBe(0);
    Http::assertNothingSent();
});

it('reports a sale once: a repeated payment callback or a repeated job sends no second copy', function () {
    trkOn();
    Http::fake(['*' => Http::response(['validationMessages' => []], 200)]);
    $order = trkPay($this->c, TRK_ALL);
    Http::assertSentCount(2);
    app(ConversionTracker::class)->orderPaid($order->refresh());
    foreach (AdConversion::query()->get() as $row) {
        (new SendAdConversion($row->id))->handle(app(ConversionTracker::class), app(IntegrationLogger::class));
    }
    expect(AdConversion::query()->where('order_id', $order->id)->count())->toBe(2);
    Http::assertSentCount(2);
});

it('marks a payload that GA4 validation rejects as failed without retrying', function () {
    trkOn();
    Http::fake([
        'www.google-analytics.com/*' => Http::response(['validationMessages' => [['fieldPath' => 'events', 'description' => 'bad value', 'validationCode' => 'VALUE_INVALID']]], 200),
        'graph.facebook.com/*' => Http::response(['error' => ['message' => 'Invalid OAuth access token']], 400),
    ]);
    $order = trkPay($this->c, TRK_ALL);
    $rows = AdConversion::query()->where('order_id', $order->id)->get()->keyBy('destination');
    expect($rows['ga4']->status)->toBe('failed')->and($rows['ga4']->last_error)->toContain('bad value')->and($rows['ga4']->attempts)->toBe(1)
        ->and($rows['meta']->status)->toBe('failed')->and($rows['meta']->response_code)->toBe(400)->and($rows['meta']->attempts)->toBe(1);
    expect(DB::table('integration_logs')->where('event', 'conversion.rejected')->count())->toBe(2);
    expect(json_encode(DB::table('integration_logs')->get()))->not->toContain('meta-token-abc')->not->toContain('ga-secret-xyz');
});

it('keeps a conversion pending and retryable when the platform answers 503, without failing the payment', function () {
    trkOn();
    Queue::fake([SendAdConversion::class]); // the worker, not the request, runs the job; the queue's own retry policy applies
    Http::fake(['*' => Http::response('', 503)]);
    $order = trkPay($this->c, TRK_ALL);
    expect($order->status)->not->toBe('pending');
    Queue::assertPushed(SendAdConversion::class, 2);
    $row = AdConversion::query()->where('order_id', $order->id)->where('destination', 'ga4')->firstOrFail();
    expect($row->status)->toBe('pending');
    expect(fn () => (new SendAdConversion($row->id))->handle(app(ConversionTracker::class), app(IntegrationLogger::class)))->toThrow(RuntimeException::class);
    $row->refresh();
    expect($row->status)->toBe('pending')->and($row->attempts)->toBe(1)->and($row->last_error)->toBe('HTTP 503')->and($row->response_code)->toBe(503);
    expect((new SendAdConversion($row->id))->tries)->toBe(5)->and((new SendAdConversion($row->id))->backoff)->toBe([30, 120, 600, 1800]);
    (new SendAdConversion($row->id))->failed(); // retries exhausted
    expect($row->refresh()->status)->toBe('failed');
});

it('re-queues pending conversions after ten minutes and expires them after three days', function () {
    trkOn();
    Queue::fake([SendAdConversion::class]);
    $order = trkPay($this->c, TRK_ALL);
    $stale = AdConversion::query()->where('order_id', $order->id)->where('destination', 'meta')->firstOrFail();
    $stale->forceFill(['created_at' => now()->subDays(4)])->save();
    $recent = AdConversion::query()->where('order_id', $order->id)->where('destination', 'ga4')->firstOrFail();
    $recent->forceFill(['created_at' => now()->subMinutes(30)])->save();
    Queue::fake([SendAdConversion::class]);
    Artisan::call('ads:resend-pending');
    expect($stale->refresh()->status)->toBe('failed')->and($stale->last_error)->toContain('expired')->and($recent->refresh()->status)->toBe('pending');
    Queue::assertPushed(SendAdConversion::class, 1);
    Queue::assertPushed(SendAdConversion::class, fn ($j) => $j->conversionId === $recent->id);
});

it('does not stop a payment from being recorded when the network to Google or Meta fails', function () {
    trkOn();
    Http::fake(['*' => fn () => throw new ConnectionException('cURL error 6: could not resolve host www.google-analytics.com?api_secret=ga-secret-xyz')]);
    $order = trkPay($this->c, TRK_ALL);
    expect($order->status)->not->toBe('pending');
    expect(AdConversion::query()->where('order_id', $order->id)->where('status', 'sent')->count())->toBe(0);
    expect(AdConversion::query()->where('order_id', $order->id)->pluck('last_error')->unique()->all())->toBe(['network error']);
    expect(json_encode(DB::table('integration_logs')->get()))->not->toContain('ga-secret-xyz');
});

it('validates a GA4 connection through the debug endpoint and records the result', function () {
    trkOn();
    $c = IntegrationConnection::query()->whereHas('provider', fn ($q) => $q->where('slug', 'ga4'))->firstOrFail();
    Http::fake(['www.google-analytics.com/*' => Http::sequence()
        ->push(['validationMessages' => []], 200)
        ->push(['validationMessages' => [['description' => 'API secret invalid']]], 200)]);
    Artisan::call('ads:validate-ga4', ['connection' => $c->id]);
    expect($c->refresh()->last_test_ok)->toBeTrue()->and($c->last_tested_at)->not->toBeNull();
    Http::assertSent(fn ($r) => str_contains($r->url(), '/debug/mp/collect'));
    Artisan::call('ads:validate-ga4', ['connection' => $c->id]);
    expect($c->refresh()->last_test_ok)->toBeFalse();
});

it('publishes only public tag IDs, and nothing at all while tracking is off', function () {
    $off = test()->getJson('/api/v1/public/tracking')->assertOk()->json('data');
    expect($off)->toBe(['enabled' => false, 'gtm_id' => null, 'ga4_id' => null, 'google_ads_id' => null, 'meta_pixel_id' => null]);
    trkOn();
    trkSetting('gtm_id', 'GTM-ABC1234');
    trkSetting('google_ads_id', 'AW-123456789');
    $on = test()->getJson('/api/v1/public/tracking')->assertOk();
    expect($on->json('data'))->toBe(['enabled' => true, 'gtm_id' => 'GTM-ABC1234', 'ga4_id' => 'G-ABCDEF1234', 'google_ads_id' => 'AW-123456789', 'meta_pixel_id' => '123456789012345']);
    expect($on->getContent())->not->toContain('secret')->not->toContain('token');
});

it('refuses malformed tag IDs in settings and unexpected fields in the checkout tracking block', function () {
    $staff = test()->staff('super-admin');
    expect(fn () => app(SettingsRegistry::class)->update('tracking', ['gtm_id' => 'GTM-<script>'], $staff))->toThrow(ValidationException::class);
    expect(fn () => app(SettingsRegistry::class)->update('tracking', ['meta_pixel_id' => 'abc'], $staff))->toThrow(ValidationException::class);
    app(SettingsRegistry::class)->update('tracking', ['gtm_id' => 'GTM-ABC1234'], $staff);
    expect(SettingsRegistry::get('tracking', 'gtm_id'))->toBe('GTM-ABC1234');

    test()->postJson(api('cart/items'), ordVps(), ordH($this->c))->assertCreated();
    test()->patchJson(api('cart'), ['country' => 'BD'], ordH($this->c))->assertOk();
    $total = (int) test()->getJson(api('cart'), ordH($this->c))->json('data.totals.due_today_minor');
    foreach ([['consent' => ['analytics' => true, 'marketing' => true], 'email' => 'x@y.z'], ['consent' => ['analytics' => true, 'marketing' => true], 'ga_client_id' => 'not-an-id'], ['consent' => ['analytics' => 'yes please']]] as $bad) {
        app('auth')->forgetGuards();
        test()->postJson(api("organizations/{$this->c['org']->id}/checkout"), ordCheckoutBody($total, ['tracking' => $bad]), ordH($this->c, ['Idempotency-Key' => Str::random(32)]))->assertStatus(422);
    }
});

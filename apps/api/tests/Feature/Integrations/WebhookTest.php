<?php

declare(strict_types=1);

use App\Core\Outbox\OutboxEvent;
use App\Core\Outbox\OutboxEventPublished;
use App\Modules\Companies\Models\Organization;
use App\Modules\Identity\Models\User;
use App\Modules\Integrations\Models\IntegrationAlert;
use App\Modules\Integrations\Models\WebhookDelivery;
use App\Modules\Integrations\Models\WebhookEndpoint;
use App\Modules\Integrations\Services\WebhookEvents;
use App\Modules\Integrations\Services\WebhookSender;
use App\Modules\Management\Services\SettingsRegistry;
use Database\Seeders\DemoContentSeeder;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;

const WH_URL = 'https://93.184.216.34/hooks/nelsis';

function whDev(string $path, string $org): string
{
    app('auth')->forgetGuards();   // tests share one application: a previous request's signed-in user must not leak

    return api("organizations/{$org}/developer/".ltrim($path, '/'));
}

/** @return array{0: array<string,string>, 1: string, 2: Organization, 3: User} owner session headers, org id */
function whOwner(): array
{
    [$owner, $org] = test()->owner();

    return [test()->bearer(test()->signIn($owner)), $org->id, $org, $owner];
}

beforeEach(function () {
    Notification::fake();
    Cache::flush();
    foreach (['auth', 'cart', 'checkout', 'payments'] as $limiter) {
        RateLimiter::for($limiter, fn () => Limit::none());
    }
});

it('creates a customer endpoint, shows the signing secret once, and stores it encrypted', function () {
    [$h, $org] = whOwner();
    $r = test()->postJson(whDev('webhooks', $org), ['url' => WH_URL, 'events' => ['order.*', 'invoice.paid']], $h)->assertCreated();
    $secret = $r->json('data.secret');
    expect($secret)->toStartWith('whsec_');
    expect(test()->getJson(whDev('webhooks', $org), $h)->getContent())->not->toContain($secret);
    expect((string) DB::table('webhook_endpoints')->value('secret'))->not->toContain($secret);
    expect(test()->postJson(whDev("webhooks/{$r->json('data.id')}/rotate-secret", $org), [], $h)->json('data.secret'))->not->toBe($secret);
});

it('rejects unsafe targets and unknown events', function () {
    [$h, $org] = whOwner();
    foreach (['http://93.184.216.34/x', 'https://10.0.0.1/x', 'https://169.254.169.254/latest', 'https://localhost/x', 'https://93.184.216.34:22/x'] as $u) {
        test()->postJson(whDev('webhooks', $org), ['url' => $u, 'events' => ['*']], $h)->assertStatus(422);
    }
    test()->postJson(whDev('webhooks', $org), ['url' => WH_URL, 'events' => ['order.exploded']], $h)->assertStatus(422);
    expect(WebhookEndpoint::query()->count())->toBe(0);
});

it('signs deliveries so the receiver can verify them, with a timestamp bound into the signature', function () {
    [$h, $org] = whOwner();
    $r = test()->postJson(whDev('webhooks', $org), ['url' => WH_URL, 'events' => ['webhook.test']], $h)->assertCreated();
    $secret = $r->json('data.secret');
    Http::fake([WH_URL => Http::response('ok', 200)]);
    test()->postJson(whDev("webhooks/{$r->json('data.id')}/test", $org), [], $h)->assertOk()->assertJsonPath('data.status', 'delivered');
    Http::assertSent(function ($req) use ($secret) {
        parse_str(str_replace(',', '&', $req->header('Nelsis-Signature')[0]), $p);

        return $req->header('Nelsis-Event')[0] === 'webhook.test' && hash_equals(hash_hmac('sha256', $p['t'].'.'.$req->body(), $secret), $p['v1']) && abs(time() - (int) $p['t']) < 30
            && ! str_contains($req->body(), $secret);
    });
});

it('retries failures with growing delays, then stops and reports the delivery as failed', function () {
    [$h, $org] = whOwner();
    $e = test()->postJson(whDev('webhooks', $org), ['url' => WH_URL, 'events' => ['*']], $h)->json('data.id');
    $code = 500;
    Http::fake(function () use (&$code) {
        return Http::response('nope', $code);
    });
    $d = test()->postJson(whDev("webhooks/{$e}/test", $org), [], $h)->json('data');
    $row = WebhookDelivery::query()->find($d['id']);
    $sender = app(WebhookSender::class);
    expect($row->status)->toBe('retrying')->and($row->attempts)->toBe(1);
    $waits = [];
    foreach ([1, 2, 3, 4, 5] as $_) {
        $before = now();
        $this->travelTo(now()->addDay());
        $sender->attempt($row->refresh());
        $row->refresh();
        if ($row->next_attempt_at) {
            $waits[] = (int) round($before->diffInMinutes($row->next_attempt_at, true) - 1440);
        }
    }
    expect($row->status)->toBe('failed')->and($row->attempts)->toBe(6)->and($row->next_attempt_at)->toBeNull();
    expect($waits)->toBe([5, 30, 120, 360]);
    // A manual retry gives it another go and, if the receiver recovers, delivers.
    $code = 200;
    test()->postJson(api("organizations/{$org}/developer/webhook-deliveries/{$row->id}/retry"), [], $h)->assertOk()->assertJsonPath('data.status', 'delivered');
});

it('switches an endpoint off on HTTP 410 and after too many failed deliveries, and alerts staff', function () {
    [$h, $org] = whOwner();
    $a = test()->postJson(whDev('webhooks', $org), ['url' => WH_URL, 'events' => ['*']], $h)->json('data.id');
    Http::fake([WH_URL => Http::response('', 410)]);
    test()->postJson(whDev("webhooks/{$a}/test", $org), [], $h)->assertOk();
    $e = WebhookEndpoint::query()->find($a);
    expect($e->enabled)->toBeFalse()->and($e->disabled_reason)->toContain('410');
    // A customer endpoint's own failure is theirs to see, not a platform page.
    expect(IntegrationAlert::query()->where('webhook_endpoint_id', $a)->count())->toBe(1);

    $b = test()->postJson(whDev('webhooks', $org), ['url' => WH_URL.'2', 'events' => ['*']], $h)->json('data.id');
    Http::fake(['*' => Http::response('', 500)]);
    $limit = max(3, (int) SettingsRegistry::int('integrations', 'webhook_disable_after'));
    $sender = app(WebhookSender::class);
    for ($i = 0; $i < $limit; $i++) {
        $d = WebhookDelivery::query()->create(['endpoint_id' => $b, 'event_id' => 'evt_'.$i, 'event_type' => 'webhook.test', 'payload' => ['x' => 1], 'status' => 'pending', 'attempts' => 5, 'next_attempt_at' => now()]);
        $sender->attempt($d);
    }
    expect(WebhookEndpoint::query()->find($b)->enabled)->toBeFalse();
    test()->postJson(whDev("webhooks/{$b}", $org), [], $h);   // route does not exist for POST: no side effects
});

it('turns an outbox event into exactly one delivery per matching endpoint of the same organisation only', function () {
    [$h, $org, $orgModel] = whOwner();
    [$h2, $org2] = whOwner();
    $mine = test()->postJson(whDev('webhooks', $org), ['url' => WH_URL, 'events' => ['invoice.*']], $h)->json('data.id');
    $other = test()->postJson(whDev('webhooks', $org), ['url' => WH_URL.'/other', 'events' => ['order.*']], $h)->json('data.id');
    $theirs = test()->postJson(whDev('webhooks', $org2), ['url' => WH_URL.'/theirs', 'events' => ['*']], $h2)->json('data.id');

    $evt = OutboxEvent::query()->create(['type' => 'invoice.paid', 'aggregate_type' => 'invoices', 'aggregate_id' => 'i1', 'available_at' => now(), 'attempts' => 0, 'payload' => ['invoice_id' => 'i1', 'organization_id' => $org, 'currency' => 'USD', 'total' => '12.5000']]);
    $fire = fn () => event(new OutboxEventPublished($evt->id, $evt->type, 'invoices', 'i1', $evt->payload));
    $fire();
    $fire();   // relaying twice must not send twice
    expect(WebhookDelivery::query()->where('endpoint_id', $mine)->count())->toBe(1);
    expect(WebhookDelivery::query()->where('endpoint_id', $theirs)->count())->toBe(0)->and(WebhookDelivery::query()->where('endpoint_id', $other)->count())->toBe(0);
    $payload = WebhookDelivery::query()->where('endpoint_id', $mine)->first()->payload;
    expect($payload['type'])->toBe('invoice.paid')->and($payload['data']['total'])->toBe('12.5000')->and($payload['data']['total'])->toBeString();
    expect(WebhookEvents::matches(['order.*'], 'order.paid'))->toBeTrue()->and(WebhookEvents::matches(['order.*'], 'invoice.paid'))->toBeFalse()->and(WebhookEvents::matches(['*'], 'x.y'))->toBeTrue();
});

it('emits order, invoice and ticket events from real state changes, with identifiers and decimal-string money only', function () {
    test()->seed(DemoContentSeeder::class);
    config(['nelsis.portal_url' => 'http://localhost:3000']);
    $c = ordCustomer();
    $org = $c['org']->id;
    $h = test()->bearer($c['token']);
    $ep = test()->postJson(whDev('webhooks', $org), ['url' => WH_URL, 'events' => ['order.*', 'invoice.*', 'ticket.created']], $h)->assertCreated()->json('data.id');
    billSubscription($c);
    test()->postJson(api("organizations/{$org}/support/tickets"), ['subject' => 'SECRET-SUBJECT-LINE', 'message' => 'SECRET-MESSAGE-BODY about my zone.', 'department_id' => supDept(), 'priority' => 'high'], H($c['token']))->assertCreated();
    test()->artisan('outbox:relay')->assertSuccessful();
    $types = WebhookDelivery::query()->where('endpoint_id', $ep)->pluck('event_type')->all();
    expect($types)->toContain('order.paid')->toContain('ticket.created');
    expect(collect($types)->contains(fn ($t) => str_starts_with($t, 'invoice.')))->toBeTrue();
    $all = WebhookDelivery::query()->where('endpoint_id', $ep)->get();
    expect($all->map(fn ($d) => json_encode($d->payload))->implode(''))->not->toContain('SECRET-SUBJECT-LINE')->not->toContain('SECRET-MESSAGE-BODY');
    foreach ($all->filter(fn ($d) => isset($d->payload['data']['total'])) as $d) {
        expect($d->payload['data']['total'])->toBeString()->toMatch('/^\d+\.\d{2,4}$/');
        expect($d->payload['data']['currency'])->toHaveLength(3);
    }
});

it('keeps the retry queue and platform endpoints to staff, and never exposes payloads or secrets there', function () {
    [$h, $org] = whOwner();
    $e = test()->postJson(whDev('webhooks', $org), ['url' => WH_URL, 'events' => ['*']], $h);
    Http::fake([WH_URL => Http::response('', 500)]);
    test()->postJson(whDev("webhooks/{$e->json('data.id')}/test", $org), [], $h)->assertOk();
    $s = ordStaff('super-admin');
    $q = test()->getJson(api('staff/integrations/webhooks/queue'), $s['h'])->assertOk();
    expect($q->json('data'))->toHaveCount(1)->and($q->json('data.0.status'))->toBe('retrying')->and($q->json('data.0.host'))->toBe('93.184.216.34');
    expect($q->getContent())->not->toContain($e->json('data.secret'))->not->toContain('payload');
    test()->postJson(api('staff/integrations/webhooks/deliveries/'.$q->json('data.0.id').'/abandon'), [], $s['h'])->assertOk()->assertJsonPath('data.status', 'abandoned');
    // Staff platform endpoints are separate from customers'.
    $p = test()->postJson(api('staff/integrations/webhooks/endpoints'), ['url' => WH_URL.'/platform', 'events' => ['order.paid']], $s['h'])->assertCreated();
    expect(test()->getJson(api('staff/integrations/webhooks/endpoints'), $s['h'])->json('data'))->toHaveCount(1);
    // Another customer cannot see or touch this organisation's endpoint.
    [$h2, $org2] = whOwner();
    test()->getJson(whDev('webhooks', $org2), $h2)->assertOk()->assertJsonCount(0, 'data');
    test()->patchJson(whDev("webhooks/{$e->json('data.id')}", $org2), ['enabled' => false], $h2)->assertStatus(404);
});

it('lets only owners and admins with API-token permission manage webhooks, and only from a session', function () {
    [$h, $org, $orgModel] = whOwner();
    $billing = test()->addMember($orgModel, 'billing');
    test()->getJson(whDev('webhooks', $org), test()->bearer(test()->signIn($billing)))->assertStatus(403);
    app('auth')->forgetGuards();
    $made = test()->postJson(api("organizations/{$org}/api-tokens"), ['name' => 'k', 'scopes' => ['org.view'], 'expires_in_days' => 30], $h);
    $key = $made->assertCreated()->json('data.token');
    test()->getJson(whDev('webhooks', $org), test()->bearer($key))->assertStatus(403);
});

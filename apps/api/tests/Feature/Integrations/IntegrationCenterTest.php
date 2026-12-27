<?php

declare(strict_types=1);

use App\Modules\Integrations\Catalog\ProviderCatalog;
use App\Modules\Integrations\Models\IntegrationAlert;
use App\Modules\Integrations\Models\IntegrationConnection;
use App\Modules\Integrations\Models\IntegrationProvider;
use Database\Seeders\IntegrationCatalogSeeder;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;

const IG_SECRET = 'sk_live_TOPSECRET_9f8e7d6c5b4a';

function ig(string $path): string
{
    return api('staff/integrations/'.ltrim($path, '/'));
}

/** A custom provider whose base URL is a literal public address, so no DNS is needed and nothing leaves the test. */
function igProvider(array $over = []): IntegrationProvider
{
    $s = ordStaff('super-admin');
    $slug = test()->postJson(ig('providers'), $over + ['name' => 'Acme API', 'category' => 'monitoring', 'base_url' => 'https://93.184.216.34', 'auth_style' => 'bearer', 'health_path' => '/v1/ping', 'version' => 'v1'], $s['h'])
        ->assertCreated()->json('data.slug');

    return IntegrationProvider::query()->where('slug', $slug)->firstOrFail();
}

function igConnection(IntegrationProvider $p, array $over = []): array
{
    $s = ordStaff('super-admin');
    $r = test()->postJson(ig('connections'), $over + ['provider' => $p->slug, 'label' => 'Main', 'credentials' => ['api_token' => IG_SECRET]], $s['h'])->assertCreated();

    return [$r->json('data.id'), $s['h'], $r];
}

beforeEach(function () {
    Notification::fake();
    Cache::flush();
    foreach (['auth', 'cart', 'checkout', 'payments'] as $limiter) {
        RateLimiter::for($limiter, fn () => Limit::none());
    }
    $this->seed(IntegrationCatalogSeeder::class);
});

it('lists a directory covering all eighteen categories, with native modules flagged rather than duplicated', function () {
    $s = ordStaff('super-admin');
    $res = test()->getJson(ig('providers'), $s['h'])->assertOk();
    $cats = collect($res->json('data'))->pluck('category')->unique()->sort()->values()->all();
    expect($cats)->toBe(collect(array_keys(ProviderCatalog::CATEGORIES))->sort()->values()->all());
    expect(count(ProviderCatalog::CATEGORIES))->toBe(18);
    $stripe = collect($res->json('data'))->firstWhere('slug', 'stripe');
    expect($stripe['testable'])->toBeTrue();
    $native = collect($res->json('data'))->first(fn ($p) => ($p['linked']['module'] ?? null) !== null);
    expect($native['testable'])->toBeFalse();
    // A native provider cannot get a second, parallel credential store.
    test()->postJson(ig('connections'), ['provider' => $native['slug'], 'label' => 'dup', 'credentials' => ['x' => 'y']], $s['h'])->assertStatus(409)->assertJsonPath('code', 'integration.managed_elsewhere');
});

it('encrypts credentials, never returns them, and only says which fields are set', function () {
    $p = igProvider();
    [$id, $h, $created] = igConnection($p);
    $created->assertJsonPath('data.credentials.0.set', true);
    foreach ([test()->getJson(ig("connections/{$id}"), $h)->getContent(), test()->getJson(ig('connections'), $h)->getContent(), $created->getContent()] as $body) {
        expect($body)->not->toContain(IG_SECRET)->not->toContain('TOPSECRET');
    }
    $raw = (string) DB::table('integration_connections')->where('id', $id)->value('credentials');
    expect($raw)->not->toContain('TOPSECRET')->not->toContain(IG_SECRET);
    expect(IntegrationConnection::query()->find($id)->credentials['api_token'])->toBe(IG_SECRET);   // decrypts server-side
    // Audit trail records the change but never the value.
    expect(DB::table('audit_logs')->where('auditable_id', $id)->get()->map(fn ($r) => json_encode($r))->implode(''))->not->toContain('TOPSECRET');
});

it('tests a connection with the right auth header, records health and detects capabilities from probes only', function () {
    Http::fake(['93.184.216.34/*' => Http::response('{"secret_body":"never stored"}', 200)]);
    $p = igProvider();
    $p->forceFill(['probes' => ['read_metrics' => ['method' => 'GET', 'path' => '/v1/metrics']], 'capabilities' => ['read_metrics', 'write_alerts']])->save();
    [$id, $h] = igConnection($p);
    $r = test()->postJson(ig("connections/{$id}/test"), ['detect_capabilities' => true], $h)->assertOk();
    expect($r->json('data.ok'))->toBeTrue()->and($r->json('data.capabilities'))->toBe(['read_metrics' => true]);
    Http::assertSent(fn ($req) => $req->hasHeader('Authorization', 'Bearer '.IG_SECRET) && str_contains($req->url(), '/v1/ping'));
    $c = IntegrationConnection::query()->find($id);
    expect($c->status)->toBe('healthy')->and($c->last_test_ok)->toBeTrue();
    // Declared-but-unprobed capabilities are claims, not detections.
    expect($c->capabilities_detected)->not->toHaveKey('write_alerts');
    // The provider's response body is never persisted.
    expect(json_encode(DB::table('integration_logs')->get()).json_encode(DB::table('integration_health_checks')->get()))->not->toContain('never stored');
});

it('never writes a secret into logs, health checks, alerts, or error text, even when the transport error echoes it', function () {
    Http::fake(fn () => throw new ConnectionException('cURL error 7: failed to connect with token '.IG_SECRET.' at https://x?api_key='.IG_SECRET));
    $p = igProvider();
    [$id, $h] = igConnection($p);
    for ($i = 0; $i < 3; $i++) {
        test()->postJson(ig("connections/{$id}/test"), [], $h)->assertOk()->assertJsonPath('data.ok', false);
    }
    $dump = collect(['integration_logs', 'integration_health_checks', 'integration_alerts', 'integration_connections'])->map(fn ($t) => DB::table($t)->get()->map(fn ($r) => collect((array) $r)->except(['credentials', 'webhook_secret'])->all())->toJson())->implode('');
    expect($dump)->not->toContain('TOPSECRET')->not->toContain(IG_SECRET);
    expect(test()->getJson(ig('logs'), $h)->getContent())->not->toContain('TOPSECRET');
});

it('raises one deduplicated alert after repeated failures and resolves it when the provider recovers', function () {
    $p = igProvider();
    [$id, $h] = igConnection($p);
    $status = 503;
    Http::fake(function () use (&$status) {
        return Http::response('', $status);
    });
    for ($i = 0; $i < 5; $i++) {
        test()->postJson(ig("connections/{$id}/test"), [], $h)->assertOk();
    }
    expect(IntegrationConnection::query()->find($id)->status)->toBe('down');
    expect(IntegrationAlert::query()->where('connection_id', $id)->where('status', '<>', 'resolved')->count())->toBe(1);
    $status = 200;
    test()->postJson(ig("connections/{$id}/test"), [], $h)->assertOk()->assertJsonPath('data.ok', true);
    expect(IntegrationAlert::query()->where('connection_id', $id)->where('status', '<>', 'resolved')->count())->toBe(0);
    expect(IntegrationConnection::query()->find($id)->status)->toBe('healthy');
});

it('refuses to enable a production connection until a test with its current credentials has passed', function () {
    $p = igProvider();
    [$id, $h] = igConnection($p, ['environment' => 'production']);
    test()->postJson(ig("connections/{$id}/enable"), [], $h)->assertStatus(409)->assertJsonPath('code', 'integration.test_required');
    Http::fake(['93.184.216.34/*' => Http::response('', 200)]);
    test()->postJson(ig("connections/{$id}/test"), [], $h)->assertOk();
    test()->postJson(ig("connections/{$id}/enable"), [], $h)->assertOk()->assertJsonPath('data.enabled', true);
    // Changing the credentials voids the test and switches production off again.
    test()->patchJson(ig("connections/{$id}"), ['credentials' => ['api_token' => 'new-token-value']], $h)->assertOk()->assertJsonPath('data.enabled', false)->assertJsonPath('data.status', 'untested');
    test()->postJson(ig("connections/{$id}/enable"), [], $h)->assertStatus(409);
    // A blank credential field keeps the stored secret.
    test()->patchJson(ig("connections/{$id}"), ['label' => 'Renamed', 'credentials' => ['api_token' => '']], $h)->assertOk();
    expect(IntegrationConnection::query()->find($id)->credentials['api_token'])->toBe('new-token-value');
    // Sandbox connections may be enabled untested.
    [$sb] = igConnection($p, ['label' => 'Sandbox one', 'environment' => 'sandbox']);
    test()->postJson(ig("connections/{$sb}/enable"), [], $h)->assertOk();
});

it('blocks server-side request forgery on provider URLs: private ranges, metadata, plain http, odd ports, credentials in the URL', function () {
    $s = ordStaff('super-admin');
    foreach (['https://10.0.0.5', 'https://127.0.0.1', 'https://169.254.169.254', 'https://192.168.1.1', 'https://[::1]'] as $u) {
        $p = igProvider(['base_url' => 'https://93.184.216.34']);
        test()->patchJson(ig("providers/{$p->slug}"), ['base_url' => $u], $s['h'])->assertStatus(422);
    }
    test()->postJson(ig('providers'), ['name' => 'X', 'category' => 'backup', 'base_url' => 'http://93.184.216.34', 'auth_style' => 'bearer', 'health_path' => '/h'], $s['h'])->assertStatus(422);
    $p = igProvider();
    foreach (['https://93.184.216.34:22', 'https://user:pw@93.184.216.34'] as $u) {
        [$id, $h] = igConnection($p, ['label' => 'c'.crc32($u)]);
        test()->patchJson(ig("connections/{$id}"), ['base_url' => $u], $h)->assertStatus(422);
    }
    // A redirect to an internal address is never followed.
    Http::fake(['93.184.216.34/*' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data'])]);
    [$id, $h] = igConnection($p, ['label' => 'redir']);
    test()->postJson(ig("connections/{$id}/test"), [], $h)->assertOk()->assertJsonPath('data.ok', false);
    Http::assertSentCount(1);
});

it('keeps the center behind its own permissions and rejects customers', function () {
    $ro = ordStaff('read-only');
    test()->getJson(ig('overview'), $ro['h'])->assertOk();
    test()->getJson(ig('connections'), $ro['h'])->assertOk();
    test()->postJson(ig('providers'), ['name' => 'x'], $ro['h'])->assertStatus(403)->assertJsonPath('code', 'auth.permission_denied');
    test()->postJson(ig('webhooks/endpoints'), ['url' => 'https://93.184.216.34/x', 'events' => ['*']], $ro['h'])->assertStatus(403);
    $none = ordStaff('content');
    test()->getJson(ig('overview'), $none['h'])->assertStatus(403);
    $c = supCustomer();
    test()->getJson(ig('overview'), H($c['token']))->assertStatus(403);
    app('auth')->forgetGuards();
    test()->getJson(ig('overview'))->assertStatus(401);
});

it('receives inbound events by unguessable token, verifies HMAC signatures, and stores no body', function () {
    $p = igProvider();
    [$id, $h] = igConnection($p);
    test()->postJson(ig("connections/{$id}/enable"), [], $h)->assertOk();
    $secret = test()->postJson(ig("connections/{$id}/inbound-secret"), [], $h)->assertOk()->json('data.webhook_secret');
    $url = parse_url(test()->getJson(ig("connections/{$id}"), $h)->json('data.inbound_url'), PHP_URL_PATH);
    $body = json_encode(['type' => 'alert.fired', 'card' => '4111111111111111', 'note' => 'PRIVATE-BODY-TEXT']);
    app('auth')->forgetGuards();
    test()->call('POST', $url, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_NELSIS_SIGNATURE' => 'sha256='.hash_hmac('sha256', $body, $secret)], $body)->assertStatus(202)->assertJsonPath('verified', true);
    test()->call('POST', $url, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_NELSIS_SIGNATURE' => 'sha256='.hash_hmac('sha256', $body.'x', $secret)], $body)->assertStatus(401);
    test()->call('POST', $url, [], [], [], ['CONTENT_TYPE' => 'application/json'], $body)->assertStatus(202)->assertJsonPath('verified', false);
    test()->call('POST', '/api/v1/integrations/inbound/'.str_repeat('a', 40), [], [], [], ['CONTENT_TYPE' => 'application/json'], $body)->assertStatus(404);
    $logs = DB::table('integration_logs')->where('direction', 'inbound')->get()->toJson();
    expect($logs)->toContain('webhook.received')->not->toContain('4111')->not->toContain('PRIVATE-BODY-TEXT');
    // A disabled connection stops accepting events.
    $s = ordStaff('super-admin');
    test()->postJson(ig("connections/{$id}/disable"), [], $s['h'])->assertOk();
    app('auth')->forgetGuards();
    test()->call('POST', $url, [], [], [], ['CONTENT_TYPE' => 'application/json'], $body)->assertStatus(404);
});

it('lets staff edit API versions and the health probe, and refuses a default that is not listed', function () {
    $p = igProvider();
    $s = ordStaff('super-admin');
    test()->getJson(ig("providers/{$p->slug}"), $s['h'])->assertOk()->assertJsonPath('data.slug', $p->slug)->assertJsonStructure(['data' => ['connections']]);
    expect(test()->getJson(ig("providers/{$p->slug}"), $s['h'])->json('data.connections'))->toBeArray();
    test()->patchJson(ig("providers/{$p->slug}"), ['versions' => [['version' => 'v1', 'status' => 'deprecated', 'note' => 'sunset soon'], ['version' => 'v2', 'status' => 'current']], 'default_version' => 'v2'], $s['h'])->assertOk()->assertJsonPath('data.default_version', 'v2');
    test()->patchJson(ig("providers/{$p->slug}"), ['default_version' => 'v9', 'versions' => [['version' => 'v2', 'status' => 'current']]], $s['h'])->assertStatus(422)->assertJsonPath('code', 'integration.version_unknown');
    [$id, $h] = igConnection($p, ['api_version' => 'v1']);
    test()->getJson(ig("connections/{$id}"), $h)->assertJsonPath('data.version_status', 'deprecated');
    test()->postJson(ig('connections'), ['provider' => $p->slug, 'label' => 'bad', 'api_version' => 'v7', 'credentials' => ['api_token' => 'x']], $h)->assertStatus(422);
});

it('refuses to delete an enabled connection and reports overview counts', function () {
    $p = igProvider();
    [$id, $h] = igConnection($p, ['environment' => 'sandbox']);
    test()->postJson(ig("connections/{$id}/enable"), [], $h)->assertOk();
    test()->deleteJson(ig("connections/{$id}"), [], $h)->assertStatus(409);
    $o = test()->getJson(ig('overview'), $h)->assertOk()->json('data');
    expect($o['connections']['total'])->toBe(1)->and($o['connections']['enabled'])->toBe(1)->and($o['categories'])->toHaveCount(18);
    test()->postJson(ig("connections/{$id}/disable"), [], $h)->assertOk();
    test()->deleteJson(ig("connections/{$id}"), [], $h)->assertNoContent();
});

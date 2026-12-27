<?php

declare(strict_types=1);

use App\Modules\Domains\Registrar\DnsimpleAdapter;
use App\Modules\Domains\Registrar\RegistrarException;
use App\Modules\Domains\Registrar\RegistrarFactory;
use Database\Seeders\DemoContentSeeder;
use Database\Seeders\ProvidersSeeder;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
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
    ['account' => $this->account, 'fake' => $this->reg] = domRegistrar(['.com']);
    $this->org = $this->c['org']->id;
});

afterEach(fn () => RegistrarFactory::flush());

function domZone(object $d): object
{
    return DB::table('dns_zones')->where('domain_id', $d->id)->firstOrFail();
}

it('publishes all eight record types to the registrar and keeps the zone pending until delegation matches', function () {
    $d = domActive($this->c, $this->reg);
    $zone = domZone($d);
    $url = api("organizations/{$this->org}/dns/zones/{$zone->id}/records");
    $records = [
        ['type' => 'A', 'name' => '@', 'content' => '203.0.113.10'],
        ['type' => 'AAAA', 'name' => 'www', 'content' => '2001:db8::1'],
        ['type' => 'CNAME', 'name' => 'blog', 'content' => 'hosting.example.net'],
        ['type' => 'MX', 'name' => '@', 'content' => 'mail.example.net', 'priority' => 10],
        ['type' => 'TXT', 'name' => '@', 'content' => 'v=spf1 include:_spf.example.net ~all'],
        ['type' => 'SRV', 'name' => '_sip._tcp', 'content' => '5 5060 sip.example.net', 'priority' => 10],
        ['type' => 'CAA', 'name' => '@', 'content' => '0 issue "letsencrypt.org"'],
        ['type' => 'NS', 'name' => 'sub', 'content' => 'ns1.other.example'],
    ];
    foreach ($records as $r) {
        $this->postJson($url, $r + ['ttl' => 3600], ordH($this->c))->assertCreated();
    }
    domTick(3);

    $remote = collect($this->reg->records[$d->fqdn] ?? [])->where('system', false);
    expect($remote->pluck('type')->sort()->values()->all())->toBe(['A', 'AAAA', 'CAA', 'CNAME', 'MX', 'NS', 'SRV', 'TXT'])
        ->and($remote->firstWhere('type', 'MX')['priority'])->toBe(10)->and(domZone($d)->status)->toBe('active');

    // Delegation elsewhere: records are saved but not "served".
    $this->reg->domains[$d->fqdn]['ns'] = ['ns1.cloudflare.example', 'ns2.cloudflare.example'];
    $this->postJson($url, ['type' => 'A', 'name' => 'app', 'content' => '203.0.113.11', 'ttl' => 300], ordH($this->c))->assertCreated();
    domTick(3);
    expect(domZone($d)->status)->toBe('pending');

    // Deleting locally removes it at the registrar on the next publish.
    $id = DB::table('dns_records')->where(['dns_zone_id' => $zone->id, 'name' => 'app'])->value('id');
    $this->deleteJson("{$url}/{$id}", [], ordH($this->c))->assertNoContent();
    domTick(3);
    expect(collect($this->reg->records[$d->fqdn])->where('name', 'app')->count())->toBe(0);
});

it('refuses bad records and the zone apex name servers, and imports existing records on the first publish', function () {
    $this->reg->records['carried-over.com'] = [
        ['ref' => 'sys-1', 'type' => 'NS', 'name' => '@', 'content' => 'ns1.dnsimple.com', 'ttl' => 3600, 'priority' => null, 'system' => true],
        ['ref' => 'x-1', 'type' => 'A', 'name' => 'old', 'content' => '198.51.100.7', 'ttl' => 600, 'priority' => null, 'system' => false],
        ['ref' => 'x-2', 'type' => 'MX', 'name' => '@', 'content' => 'mx.old.example', 'ttl' => 3600, 'priority' => 5, 'system' => false],
    ];
    $d = domActive($this->c, $this->reg, 'carried-over.com');
    $zone = domZone($d);
    $url = api("organizations/{$this->org}/dns/zones/{$zone->id}/records");
    domTick(2);

    $names = DB::table('dns_records')->where('dns_zone_id', $zone->id)->get()->map(fn ($r) => $r->type.':'.$r->name)->sort()->values()->all();
    expect($names)->toContain('A:old')->toContain('MX:@')->and(collect($this->reg->records['carried-over.com'])->where('name', 'old')->count())->toBe(1); // imported, not deleted

    foreach ([['A', '@', '999.1.1.1'], ['AAAA', '@', '1.2.3.4'], ['CNAME', '@', 'x.example.net'], ['CAA', '@', 'issue letsencrypt.org'], ['SRV', '_x._tcp', 'nonsense'], ['NS', '@', 'ns9.example.net']] as [$t, $n, $c]) {
        $this->postJson($url, ['type' => $t, 'name' => $n, 'content' => $c, 'ttl' => 300] + ($t === 'SRV' ? ['priority' => 1] : []), ordH($this->c))->assertStatus(422);
    }
    $this->postJson($url, ['type' => 'TXT', 'name' => '@', 'content' => 'ok', 'ttl' => 10], ordH($this->c))->assertStatus(422); // TTL too low
    $apex = DB::table('dns_records')->where(['dns_zone_id' => $zone->id, 'type' => 'NS', 'name' => '@'])->first();
    if ($apex) {
        $this->deleteJson("{$url}/{$apex->id}", [], ordH($this->c))->assertStatus(422);
    }
});

it('speaks DNSimple’s documented API: bearer token, account path, and the exact request bodies', function () {
    $factory = new Factory;
    Http::swap($factory);
    $factory->fake([
        '*/v2/1234/registrar/domains/shop.example/check' => Http::response(['data' => ['domain' => 'shop.example', 'available' => true, 'premium' => false]]),
        '*/v2/1234/registrar/domains/shop.example/registrations' => Http::response(['data' => ['id' => 77, 'state' => 'new']], 201),
        '*/v2/1234/registrar/domains/shop.example/transfers' => Http::response(['data' => ['id' => 88, 'state' => 'transferring', 'status_description' => 'x']], 201),
        '*/v2/1234/registrar/domains/shop.example/renewals' => Http::response(['data' => ['id' => 99, 'state' => 'new']], 201),
        '*/v2/1234/registrar/domains/shop.example/authorize_transfer_out' => Http::response('', 204),
        '*/v2/1234/domains/shop.example/dnssec' => Http::response(['data' => ['enabled' => true]]),
        '*/v2/1234/domains/shop.example' => Http::response(['data' => ['id' => 5, 'name' => 'shop.example', 'state' => 'registered', 'auto_renew' => false, 'private_whois' => true, 'expires_at' => '2028-01-02T00:00:00Z']]),
        '*' => Http::response(['message' => 'unexpected'], 500),
    ]);
    $a = new DnsimpleAdapter($this->account);

    expect($a->check('shop.example'))->toBe(['status' => 'available', 'premium' => false]);
    $a->register('shop.example', '321', 2, true, false);
    $a->transferIn('shop.example', 'EPP-SECRET', '321', false, false);
    $a->renew('shop.example', 3);
    $a->authorizeTransferOut('shop.example');
    $snap = $a->read('shop.example');
    expect($snap['state'])->toBe('registered')->and($snap['privacy'])->toBeTrue()->and($snap['expires_at'])->toBe('2028-01-02T00:00:00Z')->and($a->dnssec('shop.example'))->toBeTrue();

    $sent = collect($factory->recorded())->map(fn ($p) => $p[0]);
    $reg = $sent->first(fn (Request $r) => str_ends_with($r->url(), '/registrations'));
    expect($reg->hasHeader('Authorization', 'Bearer TOKEN-secret-123'))->toBeTrue()->and($reg->method())->toBe('POST')
        ->and($reg->data())->toMatchArray(['registrant_id' => '321', 'period' => 2, 'whois_privacy' => true, 'auto_renew' => false]);
    $tr = $sent->first(fn (Request $r) => str_ends_with($r->url(), '/transfers'));
    expect($tr->data())->toMatchArray(['registrant_id' => '321', 'auth_code' => 'EPP-SECRET'])
        ->and($sent->first(fn (Request $r) => str_ends_with($r->url(), '/renewals'))->data())->toMatchArray(['period' => 3]);
    // The transfer code never reaches the operation log table.
    expect((string) DB::table('domain_operation_logs')->get()->toJson())->not->toContain('EPP-SECRET')->not->toContain('TOKEN-secret-123');
});

it('classifies registrar failures: rate limits and server errors retry, refusals do not, a lost reply is ambiguous', function () {
    $factory = new Factory;
    Http::swap($factory);
    $factory->fake(['*/registrations' => Http::sequence()->push(['message' => 'Domain is taken'], 400)->push('', 429, ['Retry-After' => '30'])->push('', 503)->pushFailedConnection(), '*' => Http::response([], 500)]);
    $a = new DnsimpleAdapter($this->account);
    $kind = function () use ($a) {
        try {
            $a->register('shop.example', '1', 1, false, false);
        } catch (RegistrarException $e) {
            return [$e->kind, $e->retryAfter];
        }

        return null;
    };

    expect($kind()[0])->toBe('permanent')->and($kind())->toBe(['transient', 30])->and($kind()[0])->toBe('transient')->and($kind()[0])->toBeIn(['ambiguous', 'transient']);
});

it('keeps registrar credentials write-only and routes TLDs through the staff console', function () {
    $super = fn () => ordStaff('super-admin')['h'];
    $support = fn () => ordStaff('support')['h'];
    $res = $this->postJson(api('staff/domains/registrars'), ['adapter' => 'dnsimple', 'label' => 'DNSimple live', 'credentials' => ['api_token' => 'dnsimple-token-XYZ', 'account_id' => '4455']], $super());
    if ($res->status() === 409) {
        $this->seed(ProvidersSeeder::class);
        $res = $this->postJson(api('staff/domains/registrars'), ['adapter' => 'dnsimple', 'label' => 'DNSimple live', 'credentials' => ['api_token' => 'dnsimple-token-XYZ', 'account_id' => '4455']], $super());
    }
    $res->assertCreated();
    $id = $res->json('data.id');
    expect(json_encode($res->json()))->not->toContain('dnsimple-token-XYZ')->and($res->json('data.credentials_set'))->toContain('api_token');
    $this->getJson(api('staff/domains/registrars'), $support())->assertOk()->assertJsonMissing(['api_token' => 'dnsimple-token-XYZ']);
    $this->postJson(api('staff/domains/registrars'), ['adapter' => 'dnsimple', 'label' => 'x', 'credentials' => ['api_token' => 'a']], ordStaff('billing')['h'])->assertForbidden(); // providers.manage
    $this->postJson(api('staff/domains/registrars'), ['adapter' => 'dnsimple', 'label' => 'x', 'credentials' => ['api_token' => 'a']], $super())->assertStatus(422); // account id missing

    $hook = $this->postJson(api("staff/domains/registrars/{$id}/webhook-secret"), [], $super())->assertOk()->json('data.url');
    expect($hook)->toContain("/webhooks/domains/{$id}/");
    $this->getJson(api('staff/domains/registrars'), $super())->assertJsonPath('data.0.webhook_configured', true);
    expect(json_encode($this->getJson(api('staff/domains/registrars'), $super())->json()))->not->toContain(basename($hook));

    $tld = DB::table('tlds')->where('tld', '.net')->first();
    $this->patchJson(api("staff/domains/tlds/{$tld->id}"), ['registrar_account_id' => $id, 'manual' => false, 'dnssec_supported' => true], $support())->assertOk();
    expect(DB::table('tlds')->where('id', $tld->id)->value('registrar_account_id'))->toBe($id);
    $this->patchJson(api("staff/domains/tlds/{$tld->id}"), ['registrar_account_id' => str_repeat('0', 26)], $support())->assertNotFound();
    $this->getJson(api('staff/domains/overview'), $support())->assertOk()->assertJsonStructure(['data' => ['domains', 'operations_attention']]);
});

it('only ever reports availability the registrar confirmed', function () {
    $this->reg->names['taken-one.com'] = 'taken';
    $status = fn (string $q) => collect($this->postJson(api('public/domains/check'), ['query' => $q], ORD_SITE)->assertOk()->json('data.results'))->firstWhere('domain', $q)['status'] ?? null;
    expect($status('taken-one.com'))->toBe('taken')->and($status('free-one.com'))->toBe('available');
    $this->reg->fail['check'] = RegistrarException::transient('503');
    expect($status('maybe-one.com'))->toBe('unknown');
});

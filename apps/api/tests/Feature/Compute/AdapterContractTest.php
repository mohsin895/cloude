<?php

declare(strict_types=1);

use App\Modules\Compute\Providers\ComputeException;
use App\Modules\Compute\Providers\ComputeFactory;
use App\Modules\Compute\Providers\HetznerCloudAdapter;
use App\Modules\Compute\Providers\HetznerRobotAdapter;
use App\Modules\Compute\Providers\ProviderHttp;
use App\Modules\Compute\Providers\ProxmoxAdapter;
use App\Modules\Compute\Providers\ServerRef;
use App\Modules\Compute\Providers\ServerSpec;
use App\Modules\Compute\Providers\StepContext;
use App\Modules\Compute\Providers\VirtualizorAdapter;
use App\Modules\Compute\Services\ComputeRules;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

/** Replaces earlier Http::fake stubs (later stubs never win over earlier ones). */
function httpFake(array $stubs): void
{
    Http::swap(new Factory);
    Http::fake($stubs);
}

/** The ComputeException a call throws, or null if it did not throw one. */
function thrown(callable $fn): ?ComputeException
{
    try {
        $fn();
    } catch (ComputeException $e) {
        return $e;
    }

    return null;
}

beforeEach(function () {
    ComputeFactory::fake(null);
    config(['nelsis.compute.allow_private_hosts' => true]);
    RateLimiter::clear('x');
});

function hcloud(array $extra = []): HetznerCloudAdapter
{
    return new HetznerCloudAdapter(compAccount('hetzner_cloud', array_merge(['endpoint' => null, 'credentials' => ['api_token' => 'HC-TOKEN-SECRET-123']], $extra)));
}

function pve(array $extra = []): ProxmoxAdapter
{
    return new ProxmoxAdapter(compAccount('proxmox', $extra));
}

function spec(): ServerSpec
{
    return new ServerSpec('web-01', 'cx22', 'ubuntu-24.04', 'sin', 2, 4096, 40, ['12345'], [], [], null, null, true, 'srv-1', []);
}

it('creates a Hetzner Cloud server with the documented request and returns the one-time password', function () {
    httpFake(['api.hetzner.cloud/v1/servers' => Http::response(['server' => ['id' => 4242], 'action' => ['id' => 77], 'root_password' => 'Pw-hetzner-once'], 201)]);
    $r = hcloud()->step('create', new StepContext(new ServerRef(''), spec(), []));
    expect($r->task)->toBe('a:77')->and($r->state['ref'])->toBe('4242')->and($r->password)->toBe('Pw-hetzner-once');
    Http::assertSent(function (Request $q) {
        $b = $q->data();

        return $q->method() === 'POST' && $q->url() === 'https://api.hetzner.cloud/v1/servers' && $q->header('Authorization')[0] === 'Bearer HC-TOKEN-SECRET-123'
            && $b['name'] === 'web-01' && $b['server_type'] === 'cx22' && $b['image'] === 'ubuntu-24.04' && $b['location'] === 'sin' && $b['ssh_keys'] === [12345] && $b['start_after_create'] === true;
    });
    // the token never reaches the audit log of provider calls
    expect(json_encode(DB::table('compute_operation_logs')->get()))->not->toContain('HC-TOKEN-SECRET-123')->and(json_encode(DB::table('compute_operation_logs')->get()))->not->toContain('Pw-hetzner-once');
});

it('classifies provider errors so the retry queue does the right thing', function () {
    $call = fn () => hcloud()->findByName('x');
    httpFake(['*' => Http::response(['error' => ['message' => 'Invalid token']], 401)]);
    $e = thrown($call);
    expect($e?->kind)->toBe('config')->and($e->httpStatus)->toBe(401);

    httpFake(['*' => Http::response('', 503)]);
    expect(thrown($call)?->kind)->toBe('transient');

    httpFake(['*' => Http::response(['error' => ['code' => 'uniqueness_error', 'message' => 'server name is already used']], 409)]);
    $e = thrown($call);
    expect($e?->kind)->toBe('permanent')->and($e->getMessage())->toContain('already used');

    httpFake(['*' => Http::response(['error' => ['code' => 'locked', 'message' => 'server is locked']], 423)]);
    expect(thrown($call)?->kind)->toBe('transient');
});

it('honours Retry-After, stops calling the provider while it is rate limiting, and does not count it as a failure', function () {
    $a = compAccount('hetzner_cloud', ['endpoint' => null, 'credentials' => ['api_token' => 'T']]);
    $adapter = new HetznerCloudAdapter($a);
    httpFake(['*' => Http::response(['error' => ['message' => 'limit']], 429, ['Retry-After' => '45'])]);
    try {
        $adapter->findByName('x');
        $this->fail('expected a rate limit');
    } catch (ComputeException $e) {
        expect($e->kind)->toBe('transient')->and($e->retryAfter)->toBe(45)->and($e->httpStatus)->toBe(429);
    }
    expect($a->refresh()->rate_limited_until->isFuture())->toBeTrue();
    // while limited, no further request leaves the building
    httpFake(['*' => Http::response(['servers' => []], 200)]);
    $e = thrown(fn () => $adapter->findByName('x'));
    expect($e)->not->toBeNull()->and($e->kind)->toBe('transient');
    Http::assertNothingSent();
});

it('keeps to the account request budget', function () {
    $a = compAccount('hetzner_cloud', ['endpoint' => null, 'credentials' => ['api_token' => 'T'], 'requests_per_minute' => 2]);
    httpFake(['*' => Http::response(['servers' => []], 200)]);
    $adapter = new HetznerCloudAdapter($a);
    $adapter->findByName('a');
    $adapter->findByName('b');
    $e = thrown(fn () => $adapter->findByName('c'));
    expect($e?->kind)->toBe('transient')->and($e->retryAfter)->toBeGreaterThan(0);
    Http::assertSentCount(2);
});

it('reads a Hetzner server back as the control plane\'s own shape', function () {
    httpFake(['api.hetzner.cloud/v1/servers/9' => Http::response(['server' => ['id' => 9, 'name' => 'web-01', 'status' => 'running', 'rescue_enabled' => false, 'locked' => false,
        'public_net' => ['ipv4' => ['ip' => '203.0.113.7'], 'ipv6' => ['ip' => '2001:db8:1::/64']], 'server_type' => ['cores' => 2, 'memory' => 4.0, 'disk' => 40]]])]);
    $i = hcloud()->info(new ServerRef('9'));
    expect($i['power'])->toBe('running')->and($i['ipv4'])->toBe(['203.0.113.7'])->and($i['ipv6'])->toBe(['2001:db8:1::1'])->and($i['vcpu'])->toBe(2)->and($i['ram_mb'])->toBe(4096)->and($i['disk_gb'])->toBe(40);
    httpFake(['*' => Http::response(['error' => ['code' => 'not_found', 'message' => 'x']], 404)]);
    expect(hcloud()->info(new ServerRef('9')))->toBeNull();
});

it('talks to Proxmox with the API-token header and the documented endpoints', function () {
    httpFake([
        '*/api2/json/nodes/pve1/qemu/101/status/start' => Http::response(['data' => 'UPID:pve1:0001:0002:0003:qmstart:101:root@pam!nelsis:'], 200),
        '*/api2/json/cluster/nextid' => Http::response(['data' => '102'], 200),
    ]);
    $c = new StepContext(new ServerRef('101', 'pve1'), null, []);
    $r = pve()->step('start', $c);
    expect($r->task)->toStartWith('UPID:pve1');
    expect(pve()->reserveRef())->toBe('102');
    Http::assertSent(fn (Request $q) => str_ends_with($q->url(), '/api2/json/nodes/pve1/qemu/101/status/start') && $q->method() === 'POST'
        && str_starts_with($q->header('Authorization')[0], 'PVEAPIToken=root@pam!nelsis=SECRET-'));
    expect(json_encode(DB::table('compute_operation_logs')->get()))->not->toContain('SECRET-');
});

it('tells a missing Proxmox VM from an outage', function () {
    httpFake(['*/cluster/resources*' => Http::response(['data' => [['vmid' => 7, 'type' => 'qemu', 'name' => 'other', 'node' => 'pve1', 'status' => 'running']]], 200)]);
    expect(pve()->info(new ServerRef('101', 'pve1')))->toBeNull();
    httpFake(['*' => Http::response('', 502)]);
    expect(thrown(fn () => pve()->info(new ServerRef('101', 'pve1')))?->kind)->toBe('transient');
    httpFake(['*' => Http::response(['message' => 'permission check failed'], 403)]);
    expect(thrown(fn () => pve()->info(new ServerRef('101', 'pve1')))?->kind)->toBe('config');
});

it('keeps Virtualizor credentials, which travel in the query string, out of the audit log', function () {
    $a = compAccount('virtualizor', ['endpoint' => 'vz.example.test:4085', 'credentials' => ['api_key' => 'VZKEY-abc123', 'api_pass' => 'VZPASS-xyz789']]);
    httpFake(['*' => Http::response(['version' => '3.0.1', 'vs' => []], 200)]);
    (new VirtualizorAdapter($a))->verify();
    Http::assertSent(fn (Request $q) => str_contains($q->url(), 'apikey=VZKEY-abc123')); // it has to be sent, as the panel requires
    $logs = json_encode(DB::table('compute_operation_logs')->get());
    expect($logs)->not->toContain('VZKEY-abc123')->and($logs)->not->toContain('VZPASS-xyz789');
});

it('says plainly what Virtualizor and Robot cannot do instead of pretending', function () {
    $vz = new VirtualizorAdapter(compAccount('virtualizor', ['endpoint' => 'vz.example.test:4085', 'credentials' => ['api_key' => 'k', 'api_pass' => 'p']]));
    foreach (['reinstall', 'resize', 'snapshot_create', 'backup_create', 'firewall', 'rdns', 'create'] as $action) {
        expect(thrown(fn () => $vz->plan($action, new StepContext(new ServerRef('1'), null, [])))?->kind)->toBe('config', "virtualizor {$action}");
    }
    $robot = new HetznerRobotAdapter(compAccount('hetzner_robot', ['endpoint' => null, 'credentials' => ['username' => 'u', 'password' => 'p']]));
    foreach (['stop', 'snapshot_create', 'backup_create', 'resize', 'create', 'suspend'] as $action) {
        expect(thrown(fn () => $robot->plan($action, new StepContext(new ServerRef('1'), null, [])))?->kind)->toBe('config', "robot {$action}");
    }
    expect($robot->capabilities()['snapshot'])->toBeFalse()->and($robot->capabilities()['gpu'])->toBeFalse()->and($robot->capabilities()['console'])->toBeFalse();
});

it('publishes a capability matrix that matches what each adapter will actually plan', function () {
    $matrix = ComputeFactory::matrix();
    expect(array_keys($matrix))->toEqualCanonicalizing(['proxmox', 'hetzner_cloud', 'hetzner_robot', 'solusvm', 'virtualizor']);
    $accounts = ['proxmox' => pve(), 'hetzner_cloud' => hcloud()];
    foreach ($accounts as $key => $adapter) {
        foreach (ComputeRules::FEATURE as $action => $feature) {
            $supported = $adapter->capabilities()[$feature] ?? false;
            $planned = true;
            try {
                $adapter->plan($action, new StepContext(new ServerRef('1', 'pve1'), null, []));
            } catch (ComputeException) {
                $planned = false;
            }
            if ($supported) {
                expect($planned)->toBeTrue("{$key} says it supports {$action} but cannot plan it");
            } else {
                expect($planned)->toBeFalse("{$key} plans {$action} but does not declare it");
            }
        }
    }
});

it('refuses provider endpoints on private addresses in production settings', function () {
    config(['nelsis.compute.allow_private_hosts' => false]);
    httpFake(['*' => Http::response('', 200)]);
    $a = compAccount('proxmox', ['endpoint' => '10.0.0.5:8006']);
    expect(thrown(fn () => (new ProxmoxAdapter($a))->verify())?->kind)->toBe('config');
    expect(fn () => ProviderHttp::assertSafeEndpoint('https://127.0.0.1:8006'))->toThrow(ComputeException::class);
    expect(fn () => ProviderHttp::assertSafeEndpoint('https://169.254.169.254'))->toThrow(ComputeException::class);
    Http::assertNothingSent();
});

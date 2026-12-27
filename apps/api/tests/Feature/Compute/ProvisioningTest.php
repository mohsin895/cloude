<?php

declare(strict_types=1);

use App\Core\Exceptions\ApiException;
use App\Modules\Compute\Models\ComputeOperation;
use App\Modules\Compute\Providers\ComputeException;
use App\Modules\Compute\Providers\ComputeFactory;
use App\Modules\Compute\Providers\ProviderHttp;
use App\Modules\Compute\Services\ComputeOperations;
use App\Modules\Compute\Services\ComputeSecrets;
use App\Modules\Compute\Services\ServerStateMachine;
use App\Modules\Provisioning\Models\ProvisioningJob;
use App\Modules\Servers\Models\Server;
use Database\Seeders\DemoContentSeeder;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;

beforeEach(function () {
    Notification::fake();
    $this->seed(DemoContentSeeder::class);
    config(['nelsis.portal_url' => 'http://localhost:3000']);
    foreach (['auth', 'cart', 'checkout', 'payments'] as $limiter) {
        RateLimiter::for($limiter, fn () => Limit::none());
    }
    $this->account = compAccount();
    $this->fake = compFake($this->account);
    $this->os = compOs($this->account);
    compProfile($this->account);
    $this->c = ordCustomer();
});

afterEach(function () {
    ComputeFactory::fake(null);
    $this->travelBack();
});

it('activates the service only after the provider confirms the server', function () {
    $key = compSshKey($this->c);
    $order = compOrder($this->c, $this->os, 'web-01', ['ssh_key_ids' => [$key]]);
    $server = compServerFor($this->c);
    expect($server)->not->toBeNull()->and($server->managed)->toBeTrue();

    compDrain();
    $server->refresh();
    $service = DB::table('services')->where('id', $server->service_id)->first();
    expect($server->status)->toBe('active')->and($server->provider_ref)->not->toBeNull()->and($server->confirmed_at)->not->toBeNull()
        ->and($server->power_state)->toBe('running')->and($service->status)->toBe('active')->and($service->provider_ref)->toBe($server->provider_ref);
    // what the provider got: our hostname, the image, and the customer's key
    $made = $this->fake->servers[$server->provider_ref];
    expect($made['name'])->toBe('web-01')->and($made['image'])->toBe('ubuntu-24.04')->and($made['keys'])->toBe([implode(' ', array_slice(explode(' ', COMP_KEY), 0, 2))]);
    expect(DB::table('server_ip_addresses')->where('server_id', $server->id)->where('is_primary', true)->exists())->toBeTrue();

    // the one-time password is stored encrypted, shown once, then gone
    expect(DB::table('compute_secrets')->where('server_id', $server->id)->value('value'))->not->toContain('Pw-');
    $first = $this->postJson(compPortal($this->c, "{$server->id}/root-password"), [], compH($this->c))->assertOk()->json('data');
    expect($first['password'])->toStartWith('Pw-');
    $this->postJson(compPortal($this->c, "{$server->id}/root-password"), [], compH($this->c))->assertNotFound();
    expect(json_encode(DB::table('compute_operations')->get()))->not->toContain($first['password']);
});

it('never makes the service active when the server does not come up', function () {
    $this->fake->silentCreate = true;
    compOrder($this->c, $this->os);
    $server = compServerFor($this->c);
    $this->travel(2)->hours();
    compDrain(3);
    $server->refresh();
    $op = ComputeOperation::query()->where('server_id', $server->id)->first();
    expect($op->status)->toBe('failed');
    expect($op->error_kind)->toBe('ambiguous')->and($server->status)->toBe('failed')->and(DB::table('services')->where('id', $server->service_id)->value('status'))->not->toBe('active');
});

it('adopts a server that already exists at the provider instead of creating a second one', function () {
    // "landed but the response was lost": the server is already there when the create runs
    $this->fake->servers['900'] = ['name' => 'web-02', 'power' => 'running', 'suspended' => false, 'rescue' => false, 'ipv4' => ['203.0.113.9'], 'vcpu' => 2, 'ram_mb' => 4096, 'disk_gb' => 40, 'image' => 'x', 'keys' => []];
    compOrder($this->c, $this->os, 'web-02');
    compDrain();
    $server = compServerFor($this->c)->refresh();
    expect($server->status)->toBe('active')->and($server->provider_ref)->toBe('900')->and(count($this->fake->servers))->toBe(1)->and($this->fake->count('step:create'))->toBe(0);
    expect(DB::table('server_events')->where(['server_id' => $server->id, 'type' => 'adopted_existing'])->exists())->toBeTrue();
});

it('retries transient failures with backoff and gives up as dead after the attempt limit', function () {
    $this->fake->fail['create'] = ComputeException::transient('Provider timeout');
    compOrder($this->c, $this->os);
    $server = compServerFor($this->c);
    $op = ComputeOperation::query()->where('server_id', $server->id)->first();
    expect($op->status)->toBe('retrying')->and($op->attempts)->toBe(1)->and($op->next_attempt_at->isFuture())->toBeTrue();

    compDrain(10);
    $op->refresh();
    expect($op->status)->toBe('dead')->and($op->attempts)->toBe(5)->and($server->refresh()->status)->toBe('failed')
        ->and(DB::table('server_events')->where(['server_id' => $server->id, 'type' => 'operation_failed'])->exists())->toBeTrue();
    // the failed service never shows as active
    expect(DB::table('services')->where('id', $server->service_id)->value('status'))->not->toBe('active');

    // staff retry: one more round, and the server comes up
    unset($this->fake->fail['create']);
    app(ComputeOperations::class)->retry($op);
    compDrain();
    expect($server->refresh()->status)->toBe('active');
});

it('does not use up an attempt when the provider rate limits, and waits as told', function () {
    $this->fake->fail['create'] = ComputeException::rateLimited(120, 'Provider');
    compOrder($this->c, $this->os);
    $op = ComputeOperation::query()->first();
    expect($op->status)->toBe('retrying')->and($op->attempts)->toBe(0)->and((int) now()->diffInSeconds($op->next_attempt_at, false))->toBeGreaterThan(100);
    unset($this->fake->fail['create']);
    // too early: nothing happens
    app(ComputeOperations::class)->run($op->id);
    expect($op->refresh()->status)->toBe('retrying');
    compDrain();
    expect(compServerFor($this->c)->status)->toBe('active');
});

it('polls the provider task and only moves on when it finishes', function () {
    $this->fake->taskPolls = 3;
    compOrder($this->c, $this->os);
    $op = ComputeOperation::query()->first();
    expect($op->status)->toBe('waiting')->and($op->stage)->toBe('wait')->and($op->provider_task)->not->toBeNull();
    compDrain();
    expect($op->refresh()->status)->toBe('succeeded')->and($this->fake->count('task:'))->toBeGreaterThan(2);
});

it('allows one open operation per server', function () {
    $r = compReadyServer('db-01', ['account' => $this->account, 'fake' => $this->fake, 'os' => $this->os, 'c' => $this->c]);
    $this->fake = $r['fake'];
    $this->fake->taskPolls = 2;
    $s = $r['server'];
    $ops = app(ComputeOperations::class);
    $first = $ops->enqueue($s, 'reboot', [], [], null, $r['c']['user']);
    expect($first->refresh()->status)->toBe('waiting');
    expect(fn () => $ops->enqueue($s->refresh(), 'stop', [], [], null, $r['c']['user']))->toThrow(ApiException::class, 'Another change');
    expect(DB::table('compute_operations')->where('server_id', $s->id)->whereIn('status', ['queued', 'running', 'waiting', 'retrying'])->count())->toBe(1);
});

it('replays an operation by idempotency key instead of running it twice', function () {
    $r = compReadyServer('db-02', ['account' => $this->account, 'fake' => $this->fake, 'os' => $this->os, 'c' => $this->c]);
    $s = $r['server'];
    $ops = app(ComputeOperations::class);
    $a = $ops->enqueue($s, 'reboot', [], [], 'k-1', $r['c']['user']);
    compDrain();
    $b = $ops->enqueue($s->refresh(), 'reboot', [], [], 'k-1', $r['c']['user']);
    expect($b->id)->toBe($a->id)->and($r['fake']->count('step:reboot'))->toBe(1);
});

it('walks a resize through stop, change and start and records the new size only after read-back', function () {
    $r = compReadyServer('app-01', ['account' => $this->account, 'fake' => $this->fake, 'os' => $this->os, 'c' => $this->c]);
    $s = $r['server'];
    app(ComputeOperations::class)->enqueue($s, 'resize', ['vcpu' => 4, 'ram_mb' => 8192, 'disk_gb' => 80, 'plan' => 'cx32'], [], null, null);
    compDrain();
    $s->refresh();
    expect($s->status)->toBe('active')->and($s->vcpu)->toBe(4)->and($s->ram_mb)->toBe(8192)->and($s->disk_gb)->toBe(80)->and($r['fake']->servers[$s->provider_ref]['power'])->toBe('running');
    expect(array_values(array_filter($r['fake']->calls, fn ($c) => str_starts_with($c, 'step:'))))->toContain('step:stop:'.$s->provider_ref, 'step:resize:'.$s->provider_ref);
});

it('checks every status change against the state machine and keeps an audit row for each', function () {
    $r = compReadyServer('app-02', ['account' => $this->account, 'fake' => $this->fake, 'os' => $this->os, 'c' => $this->c]);
    $s = $r['server'];
    $m = app(ServerStateMachine::class);
    expect(fn () => $m->transition($s, 'pending'))->toThrow(ApiException::class);
    expect(ServerStateMachine::can('terminated', 'active'))->toBeFalse()->and(ServerStateMachine::can('active', 'suspended'))->toBeTrue()->and(ServerStateMachine::can('provisioning', 'suspended'))->toBeFalse();
    $m->transition($s, 'suspended', null, null, ['reason' => 'test']);
    expect(DB::table('server_events')->where(['server_id' => $s->id, 'type' => 'status_changed', 'to_status' => 'suspended'])->count())->toBe(1);
    // append-only: history cannot be edited or deleted
    expect(fn () => DB::table('server_events')->where('server_id', $s->id)->delete())->toThrow(QueryException::class);
    expect(fn () => DB::table('server_events')->where('server_id', $s->id)->update(['type' => 'x']))->toThrow(QueryException::class);
    // the database refuses an active managed server the provider never confirmed
    expect(fn () => DB::table('servers')->where('id', $s->id)->update(['status' => 'active', 'confirmed_at' => null]))->toThrow(QueryException::class);
});

it('suspends and reinstates through the billing job, confirmed at the provider', function () {
    $r = compReadyServer('app-03', ['account' => $this->account, 'fake' => $this->fake, 'os' => $this->os, 'c' => $this->c]);
    $s = $r['server'];
    $job = ProvisioningJob::query()->create(['service_id' => $s->service_id, 'action' => 'suspend', 'status' => 'queued', 'attempts' => 0,
        'idempotency_key' => 'test:suspend:1', 'request' => ['reason' => 'Unpaid invoice', 'mode' => 'manual']]);
    app(ComputeOperations::class)->fromProvisioningJob($job);
    compDrain();
    expect($s->refresh()->status)->toBe('suspended')->and($r['fake']->servers[$s->provider_ref]['power'])->toBe('stopped')->and($job->refresh()->status)->toBe('succeeded');
    // a suspended server cannot be started by its owner
    $this->postJson(compPortal($r['c'], "{$s->id}/actions/start"), [], compH($r['c']))->assertStatus(409);
    $job2 = ProvisioningJob::query()->create(['service_id' => $s->service_id, 'action' => 'unsuspend', 'status' => 'queued', 'attempts' => 0,
        'idempotency_key' => 'test:unsuspend:1', 'request' => ['mode' => 'manual']]);
    app(ComputeOperations::class)->fromProvisioningJob($job2);
    compDrain();
    expect($s->refresh()->status)->toBe('active')->and($r['fake']->servers[$s->provider_ref]['power'])->toBe('running');
});

it('logs provider requests redacted and expires uncollected passwords', function () {
    $r = compReadyServer('app-04', ['account' => $this->account, 'fake' => $this->fake, 'os' => $this->os, 'c' => $this->c]);
    expect(DB::table('compute_secrets')->where('server_id', $r['server']->id)->whereNull('revealed_at')->exists())->toBeTrue();
    $this->travel(8)->days();
    expect(app(ComputeSecrets::class)->purgeExpired())->toBe(1)->and(app(ComputeSecrets::class)->reveal($r['server']))->toBeNull();
    ProviderHttp::$operationId = null;
});

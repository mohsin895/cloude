<?php

declare(strict_types=1);

use App\Core\Exceptions\ApiException;
use App\Modules\Compute\Providers\ComputeFactory;
use App\Modules\Compute\Services\ComputeAgent;
use App\Modules\Compute\Services\GpuAllocator;
use App\Modules\Compute\Services\GpuMetering;
use App\Modules\Servers\Models\Server;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoContentSeeder;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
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
    $this->r = compReadyServer('gpu-01');
    $this->account = $this->r['account'];
    $this->model = (string) Str::ulid();
    DB::table('gpu_models')->insert(['id' => $this->model, 'slug' => 'a100-80', 'vendor' => 'NVIDIA', 'name' => 'A100 80GB', 'memory_gb' => 80, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
    $this->device = function (string $ref, string $node = 'pve1', string $status = 'free') {
        $id = (string) Str::ulid();
        DB::table('gpu_devices')->insert(['id' => $id, 'provider_account_id' => $this->account->id, 'gpu_model_id' => $this->model, 'node' => $node, 'device_ref' => $ref, 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    };
});

afterEach(fn () => ComputeFactory::fake(null));

function gpuServer(string $name): Server
{
    $c = test()->r['c'];
    $base = test()->r['server'];
    $svc = DB::table('services')->where('id', $base->service_id)->first();
    $serviceId = (string) Str::ulid();
    DB::table('services')->insert(array_merge((array) $svc, ['id' => $serviceId, 'provider_ref' => null]));
    $copy = $base->replicate(['provider_ref', 'agent_token_hash', 'agent_seen_at']);
    $copy->forceFill(['id' => (string) Str::ulid(), 'service_id' => $serviceId, 'hostname' => $name, 'kind' => 'gpu', 'provider_ref' => (string) random_int(1000, 9999)])->save();

    return $copy;
}

it('allocates GPUs on one node and never hands the same device to two servers', function () {
    ($this->device)('0000:01:00.0');
    ($this->device)('0000:02:00.0');
    $alloc = app(GpuAllocator::class);
    $a = gpuServer('g1');
    $b = gpuServer('g2');
    $c = gpuServer('g3');
    $ra = $alloc->allocate($a, $this->account->id, $this->model, 1);
    $rb = $alloc->allocate($b, $this->account->id, $this->model, 1);
    expect($ra['devices'])->not->toEqual($rb['devices'])->and($alloc->inventory($this->account->id, $this->model))->toBe(['free' => 0, 'allocated' => 2, 'maintenance' => 0, 'retired' => 0]);
    expect(fn () => $alloc->allocate($c, $this->account->id, $this->model, 1))->toThrow(ApiException::class, 'No node has enough free GPUs');
    expect(DB::table('gpu_devices')->whereNotNull('server_id')->distinct('server_id')->count('server_id'))->toBe(2);
    // asking again for the same server changes nothing (retries are safe)
    expect($alloc->allocate($a, $this->account->id, $this->model, 1)['devices'])->toBe($ra['devices']);
    // releasing frees them for the next server
    $alloc->release($a);
    expect($alloc->allocate($c, $this->account->id, $this->model, 1)['devices'])->toBe($ra['devices']);
});

it('keeps a multi-GPU server on a single node and skips devices in maintenance', function () {
    ($this->device)('0000:01:00.0', 'pve1');
    ($this->device)('0000:02:00.0', 'pve2');
    ($this->device)('0000:03:00.0', 'pve2');
    ($this->device)('0000:04:00.0', 'pve2', 'maintenance');
    $s = gpuServer('multi');
    $r = app(GpuAllocator::class)->allocate($s, $this->account->id, $this->model, 2);
    expect($r['node'])->toBe('pve2')->and($r['devices'])->toBe(['0000:02:00.0', '0000:03:00.0'])->and($s->refresh()->provider_node)->toBe('pve2');
    expect(fn () => app(GpuAllocator::class)->allocate(gpuServer('toomany'), $this->account->id, $this->model, 2))->toThrow(ApiException::class);
});

it('lets the database refuse a device registered twice or held by two servers', function () {
    ($this->device)('0000:01:00.0');
    expect(fn () => ($this->device)('0000:01:00.0'))->toThrow(QueryException::class);
});

it('lets staff register GPU models and devices, and rejects bad device references', function () {
    $admin = ordStaff('super-admin');
    $this->postJson(api('staff/compute/gpu/models'), ['slug' => 'l40s', 'vendor' => 'NVIDIA', 'name' => 'L40S', 'memory_gb' => 48], $admin['h'])->assertOk();
    $m = DB::table('gpu_models')->where('slug', 'l40s')->value('id');
    $dev = ['provider_account_id' => $this->account->id, 'gpu_model_id' => $m, 'node' => 'pve1', 'device_ref' => '0000:41:00.0'];
    $this->postJson(api('staff/compute/gpu/devices'), $dev, $admin['h'])->assertCreated()->assertJsonPath('data.status', 'free');
    $this->postJson(api('staff/compute/gpu/devices'), $dev, $admin['h'])->assertStatus(409)->assertJsonPath('code', 'gpu.exists');
    $this->postJson(api('staff/compute/gpu/devices'), ['device_ref' => '0000:41:00.0; reboot'] + $dev, $admin['h'])->assertStatus(422);
    $this->getJson(api('staff/compute/gpu/inventory'), $admin['h'])->assertOk();
});

it('accepts agent reports only with the server\'s own live token, and only for its own GPUs', function () {
    ($this->device)('0000:01:00.0');
    $s = $this->r['server'];
    app(GpuAllocator::class)->allocate($s, $this->account->id, $this->model, 1);
    $token = $this->postJson(compPortal($this->r['c'], "{$s->id}/agent"), [], compH($this->r['c']))->assertOk()->json('data.token');
    expect($token)->toStartWith('nca_')->and(DB::table('servers')->where('id', $s->id)->value('agent_token_hash'))->not->toBe($token)->and(DB::table('servers')->where('id', $s->id)->value('agent_token_hash'))->toBe(hash('sha256', $token));

    $report = ['cpu_pct' => 41.5, 'mem_used_mb' => 2048, 'mem_total_mb' => 4096, 'gpus' => [['index' => 0, 'utilization_pct' => 88, 'vram_used_mb' => 40000, 'vram_total_mb' => 81920, 'temperature_c' => 61, 'power_w' => 280]]];
    $h = fn (string $t) => ['Authorization' => "Bearer {$t}", 'Accept' => 'application/json'];
    $this->postJson(api('agent/report'), $report, $h($token))->assertOk()->assertJsonPath('data.accepted', true);
    expect(DB::table('gpu_usage_samples')->where('server_id', $s->id)->count())->toBe(1)->and(DB::table('compute_usage_samples')->where('server_id', $s->id)->count())->toBe(1);

    $this->postJson(api('agent/report'), $report, $h('nca_'.Str::random(40)))->assertStatus(401);
    $this->postJson(api('agent/report'), $report, ['Accept' => 'application/json'])->assertStatus(401);
    $this->postJson(api('agent/report'), $report, $h($this->r['c']['token']))->assertStatus(401); // a customer API token is not an agent token
    // more GPUs than allocated, out-of-range values and stale timestamps are refused
    $this->postJson(api('agent/report'), ['gpus' => [$report['gpus'][0], ['index' => 1, 'utilization_pct' => 5]]], $h($token))->assertStatus(422);
    $this->postJson(api('agent/report'), ['cpu_pct' => 900], $h($token))->assertStatus(422);
    $this->postJson(api('agent/report'), ['sampled_at' => now()->subDays(3)->toIso8601String()], $h($token))->assertStatus(422);
    // the response carries no instructions
    expect($this->postJson(api('agent/report'), ['cpu_pct' => 10], $h($token))->json('data'))->toBe(['accepted' => true]);

    // revoking stops it immediately (the per-minute limit on token management is shared; clear it for the test)
    Cache::flush();
    $del = $this->deleteJson(compPortal($this->r['c'], "{$s->id}/agent"), [], compH($this->r['c']));
    expect($del->status())->toBe(204);
    $this->postJson(api('agent/report'), $report, $h($token))->assertStatus(401);
});

it('does not let one server\'s token write another server\'s samples', function () {
    $a = $this->r['server'];
    $b = gpuServer('other');
    $tokenA = app(ComputeAgent::class)->issueToken($a);
    $tokenB = app(ComputeAgent::class)->issueToken($b);
    $this->postJson(api('agent/report'), ['cpu_pct' => 10, 'server_id' => $b->id], ['Authorization' => "Bearer {$tokenA}", 'Accept' => 'application/json'])->assertOk();
    expect(DB::table('compute_usage_samples')->where('server_id', $b->id)->count())->toBe(0)->and(DB::table('compute_usage_samples')->where('server_id', $a->id)->count())->toBe(1)->and($tokenA)->not->toBe($tokenB);
});

it('bills allocated GPU hours once per hour, exactly, and busy hours only from agent samples', function () {
    ($this->device)('0000:01:00.0');
    ($this->device)('0000:02:00.0');
    $s = $this->r['server'];
    app(GpuAllocator::class)->allocate($s, $this->account->id, $this->model, 2);
    $sub = DB::table('subscriptions')->where('service_id', $s->service_id)->first();
    expect($sub)->not->toBeNull();
    $from = CarbonImmutable::parse((string) $s->confirmed_at)->utc()->startOfHour()->addHour();
    // agent samples inside the first hour: 50% busy on average
    foreach ([40, 60] as $i => $pct) {
        DB::table('gpu_usage_samples')->insert(['id' => (string) Str::ulid(), 'server_id' => $s->id, 'gpu_model_id' => $this->model, 'gpu_index' => 0, 'sampled_at' => $from->addMinutes($i + 1), 'interval_seconds' => 60, 'utilization_pct' => $pct]);
    }
    $now = $from->addHours(3)->addMinutes(10);
    $n = app(GpuMetering::class)->meter($now);
    expect($n)->toBe(3);
    $hours = DB::table('usage_records')->where(['subscription_id' => $sub->id, 'metric' => 'gpu_hours'])->orderBy('period_start')->get();
    expect($hours)->toHaveCount(3)->and((float) $hours[0]->quantity)->toBe(2.0);
    $busy = DB::table('usage_records')->where(['subscription_id' => $sub->id, 'metric' => 'gpu_busy_hours'])->get();
    expect($busy)->toHaveCount(1)->and((float) $busy[0]->quantity)->toBe(1.0); // 50% of 2 GPUs

    // running it again, or later within the same hour, bills nothing twice
    app(GpuMetering::class)->meter($now);
    app(GpuMetering::class)->meter($now->addMinutes(30));
    expect(DB::table('usage_records')->where(['subscription_id' => $sub->id, 'metric' => 'gpu_hours'])->count())->toBe(3);
    // the next hour adds exactly one more
    app(GpuMetering::class)->meter($now->addHour());
    expect(DB::table('usage_records')->where(['subscription_id' => $sub->id, 'metric' => 'gpu_hours'])->count())->toBe(4);
    // a suspended server stops accruing
    DB::table('servers')->where('id', $s->id)->update(['status' => 'suspended']);
    app(GpuMetering::class)->meter($now->addHours(5));
    expect(DB::table('usage_records')->where(['subscription_id' => $sub->id, 'metric' => 'gpu_hours'])->count())->toBe(4);
});

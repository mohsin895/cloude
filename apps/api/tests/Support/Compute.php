<?php

declare(strict_types=1);

use App\Modules\Compute\Models\ComputeOperation;
use App\Modules\Compute\Providers\ComputeFactory;
use App\Modules\Compute\Services\ComputeOperations;
use App\Modules\Providers\Models\Provider;
use App\Modules\Providers\Models\ProviderAccount;
use App\Modules\Servers\Models\Server;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

const COMP_KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl test@example';

function compAccount(string $adapter = 'proxmox', array $extra = []): ProviderAccount
{
    $provider = Provider::query()->updateOrCreate(['adapter' => $adapter], ['name' => ucfirst($adapter), 'type' => 'virtualization', 'status' => 'active']);

    return ProviderAccount::query()->create(array_merge(['provider_id' => $provider->id, 'label' => ucfirst($adapter).' SG', 'endpoint' => 'pve.example.test:8006', 'status' => 'active',
        'credentials' => ['token_id' => 'root@pam!nelsis', 'token_secret' => 'SECRET-'.Str::random(20)], 'settings' => ['node' => 'pve1', 'storage' => 'local-lvm', 'backup_storage' => 'backups'],
        'requests_per_minute' => 6000], $extra));
}

function compFake(?ProviderAccount $account = null): FakeCompute
{
    $fake = new FakeCompute($account ?? compAccount());
    ComputeFactory::fake(fn () => $fake);

    return $fake;
}

function compOs(ProviderAccount $a, array $extra = []): string
{
    $id = strtolower((string) Str::ulid());
    DB::table('os_templates')->insert(array_merge(['id' => $id, 'provider_account_id' => $a->id, 'slug' => 'ubuntu-24-04-'.Str::lower(Str::random(4)), 'name' => 'Ubuntu 24.04', 'family' => 'linux', 'version' => '24.04',
        'active' => true, 'kind' => 'base', 'provider_ref' => 'ubuntu-24.04', 'min_disk_gb' => 10, 'sort' => 1, 'created_at' => now(), 'updated_at' => now()], $extra));

    return $id;
}

/** A compute profile for a seeded plan. */
function compProfile(ProviderAccount $a, string $product = 'vps', string $plan = 'vps-2', string $kind = 'vps', array $spec = []): string
{
    $id = strtolower((string) Str::ulid());
    DB::table('compute_profiles')->insert(['id' => $id, 'plan_id' => ordPlan($product, $plan), 'provider_account_id' => $a->id, 'location_id' => null, 'kind' => $kind,
        'spec' => json_encode(array_merge(['plan' => 'cx22', 'vcpu' => 2, 'ram_mb' => 4096, 'disk_gb' => 40, 'bandwidth_gb' => 1000, 'max_snapshots' => 2], $spec)), 'active' => true, 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

function compSshKey(array $c, string $name = 'laptop'): string
{
    return test()->postJson(api("organizations/{$c['org']->id}/ssh-keys"), ['name' => $name, 'public_key' => COMP_KEY], ordH($c))->assertCreated()->json('data.id');
}

/** Orders a VPS with server details and pays it; returns the order id. */
function compOrder(array $c, string $osId, string $hostname = 'web-01', array $compute = [], string $product = 'vps', string $plan = 'vps-2'): string
{
    $item = ['kind' => 'service', 'plan_id' => ordPlan($product, $plan), 'cycle' => 'monthly', 'config' => ['location' => 'sin', 'compute' => array_merge(['hostname' => $hostname, 'os_template_id' => $osId], $compute)]];
    $id = ordPlace($c, [$item])->assertCreated()->json('data.id');
    ordSandbox(ordPay($c, $id)->json('data.next.url'), 'approve')->assertOk();

    return $id;
}

function compServerFor(array $c): ?Server
{
    return Server::query()->where('organization_id', $c['org']->id)->first();
}

function compPortal(array $c, string $path = ''): string
{
    return api("organizations/{$c['org']->id}/servers".($path !== '' ? "/{$path}" : ''));
}

function compH(array $c): array
{
    return ordH($c, ['Idempotency-Key' => Str::random(32)]);
}

/** Runs due polls and retries until nothing is left (the scheduler's job, with the clock moved). */
function compDrain(int $rounds = 12): void
{
    for ($i = 0; $i < $rounds; $i++) {
        $this_ids = ComputeOperation::query()->whereIn('status', ['queued', 'retrying', 'waiting'])->pluck('id');
        if ($this_ids->isEmpty()) {
            return;
        }
        test()->travel(10)->minutes();
        foreach ($this_ids as $id) {
            app(ComputeOperations::class)->run($id);
        }
    }
}

/** An active managed server for one customer, created through the real order flow. @return array{c: array, server: Server, fake: FakeCompute, account: ProviderAccount} */
function compReadyServer(string $hostname = 'web-01', ?array $existing = null): array
{
    if ($existing) {
        ['account' => $account, 'fake' => $fake, 'os' => $os, 'c' => $c] = $existing;
    } else {
        $account = compAccount();
        $fake = compFake($account);
        $os = compOs($account);
        compProfile($account);
        $c = ordCustomer();
    }
    compOrder($c, $os, $hostname);
    compDrain();
    $server = compServerFor($c);

    return ['c' => $c, 'server' => $server->refresh(), 'fake' => $fake, 'account' => $account, 'os' => $os];
}

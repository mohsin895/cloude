<?php

declare(strict_types=1);

namespace App\Modules\Compute\Services;

use App\Modules\Compute\Providers\ComputeAdapter;
use App\Modules\Compute\Providers\ComputeException;
use App\Modules\Compute\Providers\ComputeFactory;
use App\Modules\Compute\Providers\ServerRef;
use App\Modules\Providers\Models\ProviderAccount;
use App\Modules\Servers\Models\Server;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Reads managed servers back from their providers (power, addresses, traffic, metrics). Records
 * what the provider says; it never starts a change, and it leaves a server that has an open operation alone.
 */
final class ComputeSync
{
    public function __construct(private readonly ServerStateMachine $machine) {}

    /** @return array{synced: int, failed: int} */
    public function syncAll(): array
    {
        $out = ['synced' => 0, 'failed' => 0];
        $servers = Server::query()->where('managed', true)->whereIn('status', ['active', 'rescue', 'suspended'])->whereNotNull('provider_account_id')
            ->whereNotExists(fn ($q) => $q->from('compute_operations')->whereColumn('compute_operations.server_id', 'servers.id')->whereIn('status', ['queued', 'running', 'waiting', 'retrying']))->get();
        foreach ($servers as $server) {
            try {
                $this->sync($server) ? $out['synced']++ : $out['failed']++;
            } catch (\Throwable $e) {
                Log::warning('compute.sync_error', ['server' => $server->id, 'error' => $e->getMessage()]);
                $out['failed']++;
            }
        }

        return $out;
    }

    public function sync(Server $server): bool
    {
        $account = ProviderAccount::query()->with('provider')->find($server->provider_account_id);
        if (! $account || $account->status !== 'active') {
            return false;
        }
        $adapter = ComputeFactory::for($account);
        try {
            $info = $adapter->info(ServerRef::of($server));
        } catch (ComputeException $e) {
            $server->forceFill(['status_message' => 'Last sync failed: '.$e->getMessage()])->save();

            return false;
        }
        if ($info === null) {
            $server->forceFill(['status_message' => 'The provider does not list this server. Staff have been alerted.'])->save();
            $this->machine->event($server, 'missing_at_provider');

            return false;
        }
        $patch = ['power_synced_at' => now(), 'status_message' => null];
        if ($info['power'] !== 'unknown') {
            $patch['power_state'] = $info['power'];
        }
        if ($info['suspended'] === true && $server->status === 'active') {
            $this->machine->event($server, 'provider_suspended_unexpectedly', null, null, null, null, ['state' => $info['state']]);
        }
        if (isset($info['traffic_out_bytes']) || isset($info['traffic_in_bytes'])) {
            $patch['provider_info'] = array_merge((array) $server->provider_info, ['traffic' => ['month' => now()->format('Y-m'), 'in' => $info['traffic_in_bytes'] ?? null, 'out' => $info['traffic_out_bytes'] ?? null]]);
        }
        $server->forceFill($patch)->save();
        $this->ips($server, $info);
        if (($adapter->capabilities()['metrics'] ?? false)) {
            $this->metrics($server, $adapter);
        }

        return true;
    }

    /** @param array<string, mixed> $info */
    private function ips(Server $server, array $info): void
    {
        $have = DB::table('server_ip_addresses')->where('server_id', $server->id)->pluck('address')->all();
        $hasV4 = DB::table('server_ip_addresses')->where(['server_id' => $server->id, 'version' => 4])->exists();
        foreach ([4 => $info['ipv4'], 6 => $info['ipv6']] as $v => $addrs) {
            foreach ((array) $addrs as $addr) {
                if (in_array($addr, $have, true) || DB::table('server_ip_addresses')->where('address', $addr)->exists()) {
                    continue;
                }
                DB::table('server_ip_addresses')->insert(['id' => strtolower((string) Str::ulid()), 'server_id' => $server->id, 'address' => $addr, 'version' => $v,
                    'is_primary' => $v === 4 && ! $hasV4, 'created_at' => now(), 'updated_at' => now()]);
                $hasV4 = $hasV4 || $v === 4;
            }
        }
    }

    private function metrics(Server $server, ComputeAdapter $adapter): void
    {
        $since = DB::table('compute_usage_samples')->where(['server_id' => $server->id, 'source' => 'provider'])->max('sampled_at');
        $since = $since ? CarbonImmutable::parse((string) $since) : CarbonImmutable::now()->subHours(3);
        try {
            $rows = $adapter->metrics(ServerRef::of($server), $since);
        } catch (ComputeException) {
            return;
        }
        $insert = array_map(fn ($r) => ['id' => strtolower((string) Str::ulid()), 'server_id' => $server->id, 'sampled_at' => $r['at'], 'interval_seconds' => $r['interval'], 'source' => 'provider',
            'cpu_pct' => $r['cpu_pct'], 'mem_used_mb' => $r['mem_used_mb'], 'mem_total_mb' => $r['mem_total_mb'], 'disk_read_bytes' => $r['disk_read_bytes'], 'disk_write_bytes' => $r['disk_write_bytes'],
            'net_in_bytes' => $r['net_in_bytes'], 'net_out_bytes' => $r['net_out_bytes']], $rows);
        foreach (array_chunk($insert, 200) as $chunk) {
            DB::table('compute_usage_samples')->insertOrIgnore($chunk);
        }
    }

    public function prune(): int
    {
        $cut = now()->subDays((int) config('nelsis.compute.sample_retention_days', 35));

        return DB::table('compute_usage_samples')->where('sampled_at', '<', $cut)->delete() + DB::table('gpu_usage_samples')->where('sampled_at', '<', $cut)->delete();
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Compute\Services;

use App\Core\Exceptions\ApiException;
use App\Modules\Servers\Models\Server;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Hands out physical GPU devices. A device belongs to at most one server (a database CHECK and a row lock
 * enforce it), all devices of one server sit on one node, and a server never gets fewer devices than it
 * paid for: no capacity means no allocation, and the order goes to staff instead.
 */
final class GpuAllocator
{
    /** @return array{node: string, devices: list<string>} */
    public function allocate(Server $server, string $accountId, string $gpuModelId, int $count): array
    {
        return DB::transaction(function () use ($server, $accountId, $gpuModelId, $count) {
            $already = DB::table('gpu_devices')->where('server_id', $server->id)->get(['id', 'node', 'device_ref']);
            if ($already->count() >= $count) {
                return ['node' => (string) $already->first()->node, 'devices' => $already->pluck('device_ref')->all()];
            }
            $free = DB::table('gpu_devices')->where(['provider_account_id' => $accountId, 'gpu_model_id' => $gpuModelId, 'status' => 'free'])->whereNull('server_id')
                ->orderBy('node')->orderBy('device_ref')->lockForUpdate()->get(['id', 'node', 'device_ref']);
            $node = $free->groupBy('node')->filter(fn ($g) => $g->count() >= $count)->sortBy(fn ($g) => $g->count())->keys()->first();
            if ($node === null) {
                throw ApiException::make('gpu.no_capacity', 'No node has enough free GPUs of this model.', 409);
            }
            $take = $free->where('node', $node)->take($count)->values();
            DB::table('gpu_devices')->whereIn('id', $take->pluck('id'))->update(['status' => 'allocated', 'server_id' => $server->id, 'updated_at' => now()]);
            DB::table('gpu_allocations')->updateOrInsert(['server_id' => $server->id, 'gpu_model_id' => $gpuModelId], ['id' => strtolower((string) Str::ulid()), 'count' => $count, 'created_at' => now(), 'updated_at' => now()]);
            $server->forceFill(['provider_node' => (string) $node])->save();

            return ['node' => (string) $node, 'devices' => $take->pluck('device_ref')->all()];
        });
    }

    public function release(Server $server): void
    {
        DB::transaction(function () use ($server) {
            DB::table('gpu_devices')->where('server_id', $server->id)->update(['status' => 'free', 'server_id' => null, 'updated_at' => now()]);
            DB::table('gpu_allocations')->where('server_id', $server->id)->delete();
        });
    }

    /** @return array{free: int, allocated: int, maintenance: int, retired: int} */
    public function inventory(string $accountId, ?string $gpuModelId = null): array
    {
        $rows = DB::table('gpu_devices')->where('provider_account_id', $accountId)->when($gpuModelId, fn ($q, $m) => $q->where('gpu_model_id', $m))->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        return ['free' => (int) ($rows['free'] ?? 0), 'allocated' => (int) ($rows['allocated'] ?? 0), 'maintenance' => (int) ($rows['maintenance'] ?? 0), 'retired' => (int) ($rows['retired'] ?? 0)];
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Compute\Services;

use App\Core\Exceptions\ApiException;
use App\Modules\Servers\Models\Server;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Receives resource samples pushed by a small agent the customer installs on their own server. Provider
 * APIs do not report GPU utilisation or guest memory, so these are the only source for them. Each server has
 * its own token (only a hash is stored); the agent can only write samples for its own server; it never
 * receives commands.
 */
final class ComputeAgent
{
    public function issueToken(Server $server): string
    {
        $token = 'nca_'.Str::random(40);
        $server->forceFill(['agent_token_hash' => hash('sha256', $token), 'agent_seen_at' => null])->save();

        return $token;
    }

    public function revoke(Server $server): void
    {
        $server->forceFill(['agent_token_hash' => null])->save();
    }

    public function authenticate(Server $server, ?string $token): bool
    {
        return $token !== null && $server->agent_token_hash !== null && hash_equals($server->agent_token_hash, hash('sha256', $token)) && in_array($server->status, ['active', 'rescue'], true);
    }

    /** @param array<string, mixed> $d validated report */
    public function ingest(Server $server, array $d): void
    {
        $at = isset($d['sampled_at']) ? CarbonImmutable::parse((string) $d['sampled_at'])->utc()->startOfMinute() : CarbonImmutable::now()->utc()->startOfMinute();
        if ($at->isFuture() && $at->diffInSeconds(now()) > 300 || $at->lt(now()->subDay())) {
            throw ApiException::make('agent.time', 'The sample time is outside the accepted window.', 422);
        }
        $gpus = (array) ($d['gpus'] ?? []);
        $allowed = (int) DB::table('gpu_allocations')->where('server_id', $server->id)->sum('count');
        if (count($gpus) > $allowed) {
            throw ApiException::make('agent.gpus', 'More GPUs reported than are allocated to this server.', 422);
        }
        DB::transaction(function () use ($server, $d, $at, $gpus) {
            DB::table('compute_usage_samples')->insertOrIgnore(['id' => strtolower((string) Str::ulid()), 'server_id' => $server->id, 'sampled_at' => $at, 'interval_seconds' => 60, 'source' => 'agent',
                'cpu_pct' => $d['cpu_pct'] ?? null, 'mem_used_mb' => $d['mem_used_mb'] ?? null, 'mem_total_mb' => $d['mem_total_mb'] ?? null, 'disk_used_gb' => $d['disk_used_gb'] ?? null,
                'net_in_bytes' => $d['net_in_bytes'] ?? null, 'net_out_bytes' => $d['net_out_bytes'] ?? null]);
            $model = DB::table('gpu_allocations')->where('server_id', $server->id)->value('gpu_model_id');
            foreach ($gpus as $g) {
                DB::table('gpu_usage_samples')->insertOrIgnore(['id' => strtolower((string) Str::ulid()), 'server_id' => $server->id, 'gpu_model_id' => $model, 'gpu_index' => (int) $g['index'], 'sampled_at' => $at,
                    'interval_seconds' => 60, 'utilization_pct' => $g['utilization_pct'], 'vram_used_mb' => $g['vram_used_mb'] ?? null, 'vram_total_mb' => $g['vram_total_mb'] ?? null,
                    'temperature_c' => $g['temperature_c'] ?? null, 'power_w' => $g['power_w'] ?? null]);
            }
            $server->forceFill(['agent_seen_at' => now()])->save();
        });
    }
}

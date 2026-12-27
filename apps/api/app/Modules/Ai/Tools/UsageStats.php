<?php

declare(strict_types=1);

namespace App\Modules\Ai\Tools;

use Illuminate\Support\Facades\DB;

/** Percentile summary of a server's monitoring samples plus a rule-based right-sizing signal. */
final class UsageStats
{
    /** @return array<string, mixed> */
    public static function summary(string $serverId, int $days, int $diskGb): array
    {
        $r = DB::table('compute_usage_samples')->where('server_id', $serverId)->where('sampled_at', '>=', now()->subDays($days))
            ->selectRaw('count(*) as n, avg(cpu_pct) as cpu_avg, percentile_cont(0.95) within group (order by cpu_pct) as cpu_p95, max(cpu_pct) as cpu_max,
                avg(100.0*mem_used_mb/nullif(mem_total_mb,0)) as mem_avg, percentile_cont(0.95) within group (order by 100.0*mem_used_mb/nullif(mem_total_mb,0)) as mem_p95,
                max(disk_used_gb) as disk_max, min(sampled_at) as first_at')->first();
        $n = (int) $r->n;
        if ($n < 24) {
            return ['samples' => $n, 'days' => $days, 'status' => 'insufficient_data', 'note' => 'Fewer than 24 monitoring samples are stored, so no sizing judgement can be made.'];
        }
        $cpu = round((float) $r->cpu_p95, 1);
        $mem = round((float) $r->mem_p95, 1);
        $disk = $diskGb > 0 && $r->disk_max !== null ? round(100 * (float) $r->disk_max / $diskGb, 1) : null;
        $signals = [];
        if ($cpu >= 85 || $mem >= 90 || ($disk !== null && $disk >= 90)) {
            $signals[] = 'under_provisioned: at least one resource is near its limit at the 95th percentile';
        } elseif ($cpu < 20 && $mem < 40 && ($disk === null || $disk < 60)) {
            $signals[] = 'over_provisioned: CPU, memory and disk stay low at the 95th percentile; a smaller plan could fit';
        } else {
            $signals[] = 'appropriately_sized: usage is moderate';
        }

        return ['samples' => $n, 'days' => $days, 'status' => 'ok', 'cpu_pct' => ['average' => round((float) $r->cpu_avg, 1), 'p95' => $cpu, 'max' => round((float) $r->cpu_max, 1)],
            'memory_pct' => ['average' => round((float) $r->mem_avg, 1), 'p95' => $mem], 'disk_used_pct_of_plan' => $disk, 'sizing_signal' => $signals[0],
            'method' => 'Thresholds: under-provisioned at p95 CPU >= 85%, memory >= 90% or disk >= 90%; over-provisioned at p95 CPU < 20%, memory < 40% and disk < 60%.'];
    }
}

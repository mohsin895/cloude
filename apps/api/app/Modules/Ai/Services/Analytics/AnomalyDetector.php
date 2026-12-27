<?php

declare(strict_types=1);

namespace App\Modules\Ai\Services\Analytics;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Statistical anomaly detection on stored monitoring samples (compute_usage_samples). For each metric the recent window is
 * compared with the median and median absolute deviation (MAD) of the preceding baseline: a point is anomalous when its
 * robust z-score is at least 4, and an anomaly is reported only when 3 consecutive points qualify, which suppresses single
 * spikes. No language model is involved; the result says how much data it was based on, and refuses to judge on too little.
 */
final class AnomalyDetector
{
    public const MIN_BASELINE = 48;

    public const MIN_RECENT = 6;

    public const Z = 4.0;

    public const RUN = 3;

    /** @return array<string, mixed> */
    public function forServer(string $serverId, int $recentHours = 6, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $recentFrom = $now->subHours($recentHours);
        $rows = DB::table('compute_usage_samples')->where('server_id', $serverId)->where('sampled_at', '>=', $now->subDays(8))->where('sampled_at', '<=', $now)
            ->orderBy('sampled_at')->get(['sampled_at', 'cpu_pct', 'mem_used_mb', 'mem_total_mb', 'disk_used_gb']);
        $base = $rows->filter(fn ($r) => CarbonImmutable::parse($r->sampled_at)->lt($recentFrom));
        $recent = $rows->filter(fn ($r) => CarbonImmutable::parse($r->sampled_at)->gte($recentFrom))->values();
        $out = ['server_id' => $serverId, 'method' => 'robust z-score (median/MAD) of the last '.$recentHours.' h against the previous days; reported when >= '.self::RUN.' consecutive points have |z| >= '.self::Z,
            'baseline_samples' => $base->count(), 'recent_samples' => $recent->count(), 'anomalies' => []];
        if ($base->count() < self::MIN_BASELINE || $recent->count() < self::MIN_RECENT) {
            return $out + ['status' => 'insufficient_data', 'note' => 'Needs at least '.self::MIN_BASELINE.' baseline and '.self::MIN_RECENT.' recent samples; nothing can be said yet.'];
        }
        $metrics = [
            'cpu_pct' => fn ($r) => $r->cpu_pct === null ? null : (float) $r->cpu_pct,
            'memory_pct' => fn ($r) => ($r->mem_total_mb ?? 0) > 0 && $r->mem_used_mb !== null ? 100.0 * $r->mem_used_mb / $r->mem_total_mb : null,
            'disk_used_gb' => fn ($r) => $r->disk_used_gb === null ? null : (float) $r->disk_used_gb,
        ];
        foreach ($metrics as $name => $get) {
            $b = $base->map($get)->filter(fn ($v) => $v !== null)->values()->all();
            if (count($b) < self::MIN_BASELINE) {
                continue;
            }
            $med = $this->median($b);
            $mad = max($this->median(array_map(fn ($v) => abs($v - $med), $b)), $name === 'disk_used_gb' ? max(0.05, abs($med) * 0.005) : 1.0);
            $run = [];
            $flush = function () use (&$run, &$out, $name, $med): void {
                if (count($run) >= self::RUN) {
                    $peak = $run[0];
                    foreach ($run as $point) {
                        if (abs($point['z']) > abs($peak['z'])) {
                            $peak = $point;
                        }
                    }
                    $out['anomalies'][] = ['metric' => $name, 'direction' => $peak['z'] > 0 ? 'high' : 'low', 'from' => $run[0]['at'], 'to' => $run[count($run) - 1]['at'], 'points' => count($run),
                        'peak_value' => round($peak['v'], 2), 'baseline_median' => round($med, 2), 'robust_z' => round($peak['z'], 1)];
                }
                $run = [];
            };
            foreach ($recent as $r) {
                $v = $get($r);
                if ($v === null) {
                    continue;
                }
                $z = 0.6745 * ($v - $med) / $mad;
                if (abs($z) >= self::Z) {
                    $run[] = ['at' => CarbonImmutable::parse($r->sampled_at)->toIso8601String(), 'v' => $v, 'z' => $z];
                } else {
                    $flush();
                }
            }
            $flush();
        }

        return $out + ['status' => $out['anomalies'] ? 'anomalies' : 'normal'];
    }

    /** @param list<float> $v */
    private function median(array $v): float
    {
        sort($v);
        $n = count($v);

        return $n % 2 ? $v[intdiv($n, 2)] : ($v[$n / 2 - 1] + $v[$n / 2]) / 2;
    }
}

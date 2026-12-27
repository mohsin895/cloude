<?php

declare(strict_types=1);

namespace App\Modules\Ai\Services\Analytics;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Linear-trend forecast (ordinary least squares on hourly means of the last 14 days) for disk, memory or CPU. It reports the
 * fit quality (R²), the sample span and an approximate 95% band, and refuses to forecast when there is too little history or
 * no clear trend, rather than extrapolating noise. It is a trend projection, not a prediction of future workload changes.
 */
final class ResourceForecaster
{
    public const MIN_HOURS = 72;

    public const MIN_SPAN_DAYS = 3.0;

    public const MIN_R2 = 0.3;

    /** @return array<string, mixed> */
    public function forecast(string $serverId, string $metric, int $horizonDays = 30, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $server = DB::table('servers')->where('id', $serverId)->first(['disk_gb', 'ram_mb', 'vcpu']);
        $out = ['server_id' => $serverId, 'metric' => $metric, 'horizon_days' => $horizonDays, 'method' => 'OLS linear trend on hourly means, last 14 days; threshold 90% for disk and memory, 85% for CPU'];
        if (! $server) {
            return $out + ['status' => 'unknown_server'];
        }
        [$col, $capacity, $threshold, $unit] = match ($metric) {
            'disk' => ['disk_used_gb', (float) $server->disk_gb, 90.0, 'GB'],
            'memory' => ['mem_used_mb', (float) $server->ram_mb, 90.0, 'MB'],
            default => ['cpu_pct', 100.0, 85.0, '%'],
        };
        $hourly = DB::table('compute_usage_samples')->where('server_id', $serverId)->where('sampled_at', '>=', $now->subDays(14))->whereNotNull($col)
            ->selectRaw("date_trunc('hour', sampled_at) as h, avg({$col})::float as v")->groupByRaw("date_trunc('hour', sampled_at)")->orderBy('h')->get();
        $out += ['unit' => $unit, 'capacity' => $capacity, 'hourly_points' => $hourly->count()];
        if ($hourly->count() < self::MIN_HOURS) {
            return $out + ['status' => 'insufficient_data', 'note' => 'Needs at least '.self::MIN_HOURS.' hours of samples; no forecast is made.'];
        }
        $t0 = CarbonImmutable::parse($hourly->first()->h);
        $xs = $hourly->map(fn ($r) => $t0->diffInSeconds(CarbonImmutable::parse($r->h), false) / 86400)->all();
        $ys = $hourly->map(fn ($r) => (float) $r->v)->all();
        $span = max($xs);
        if ($span < self::MIN_SPAN_DAYS) {
            return $out + ['status' => 'insufficient_data', 'note' => 'The samples cover less than '.self::MIN_SPAN_DAYS.' days; no forecast is made.'];
        }
        $n = count($xs);
        $mx = array_sum($xs) / $n;
        $my = array_sum($ys) / $n;
        $sxx = $sxy = $syy = 0.0;
        foreach ($xs as $i => $x) {
            $sxx += ($x - $mx) ** 2;
            $sxy += ($x - $mx) * ($ys[$i] - $my);
            $syy += ($ys[$i] - $my) ** 2;
        }
        if ($sxx <= 0.0) {
            return $out + ['status' => 'insufficient_data'];
        }
        $slope = $sxy / $sxx;
        $icpt = $my - $slope * $mx;
        $r2 = $syy > 0 ? ($sxy ** 2) / ($sxx * $syy) : 0.0;
        $resid = 0.0;
        foreach ($xs as $i => $x) {
            $resid += ($ys[$i] - ($icpt + $slope * $x)) ** 2;
        }
        $sd = sqrt($resid / max(1, $n - 2));
        $nowX = $t0->diffInSeconds($now, false) / 86400;
        $current = $icpt + $slope * $nowX;
        $projected = $icpt + $slope * ($nowX + $horizonDays);
        $limit = $capacity * $threshold / 100.0;
        $daysToLimit = null;
        if ($slope > 1e-9 && $current < $limit) {
            $daysToLimit = round(($limit - $current) / $slope, 1);
        } elseif ($current >= $limit) {
            $daysToLimit = 0.0;
        }
        $confidence = $r2 >= 0.8 && $span >= 7 ? 'high' : ($r2 >= 0.5 ? 'medium' : 'low');
        $out += ['span_days' => round($span, 1), 'r_squared' => round($r2, 3), 'slope_per_day' => round($slope, 4), 'current_estimate' => round($current, 2),
            'projected_at_horizon' => round($projected, 2), 'band_95' => [round($projected - 1.96 * $sd, 2), round($projected + 1.96 * $sd, 2)], 'limit' => round($limit, 2), 'confidence' => $confidence];
        if ($r2 < self::MIN_R2) {
            return $out + ['status' => 'no_clear_trend', 'days_to_limit' => null, 'note' => 'The data does not follow a straight-line trend (R² below '.self::MIN_R2.'); no projection should be relied on.'];
        }

        return $out + ['status' => 'ok', 'days_to_limit' => $daysToLimit];
    }
}

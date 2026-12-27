<?php

declare(strict_types=1);

namespace App\Modules\Compute\Services;

use App\Modules\Billing\Services\UsageBilling;
use App\Modules\Subscriptions\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * GPU usage for billing, written as ordinary usage records so the existing monthly invoicing prices them:
 *   gpu_hours       allocated GPU-hours (count × hours the server was active with its GPUs attached)
 *   gpu_busy_hours  the same weighted by measured utilisation; only from agent samples, and only invoiced
 *                   when a metered price exists for it. Nothing is priced here.
 * One record per subscription per hour; the idempotency key makes a rerun harmless.
 */
final class GpuMetering
{
    public const ALLOCATED = 'gpu_hours';

    public const BUSY = 'gpu_busy_hours';

    private const MAX_CATCH_UP_HOURS = 72;

    public function __construct(private readonly UsageBilling $usage) {}

    public function meter(?CarbonImmutable $now = null): int
    {
        $until = ($now ?? CarbonImmutable::now())->utc()->startOfHour();
        $n = 0;
        $servers = DB::table('servers as s')->join('gpu_allocations as a', 'a.server_id', '=', 's.id')->where('s.managed', true)->whereIn('s.status', ['active', 'rescue'])->whereNotNull('s.confirmed_at')
            ->groupBy('s.id', 's.service_id', 's.confirmed_at')->selectRaw('s.id, s.service_id, s.confirmed_at, sum(a.count) as gpus')->get();
        foreach ($servers as $s) {
            $sub = Subscription::query()->where('service_id', $s->service_id)->whereIn('status', ['active', 'past_due'])->first();
            if (! $sub) {
                continue;
            }
            $last = DB::table('usage_records')->where(['subscription_id' => $sub->id, 'metric' => self::ALLOCATED])->max('period_end');
            $from = $last ? CarbonImmutable::parse((string) $last)->utc() : CarbonImmutable::parse((string) $s->confirmed_at)->utc()->startOfHour()->addHour();
            $from = $from->max($until->subHours(self::MAX_CATCH_UP_HOURS));
            for ($h = $from; $h->lessThan($until); $h = $h->addHour()) {
                $key = "gpu:{$sub->id}:".$h->format('Y-m-d\TH');
                $this->usage->record($sub, self::ALLOCATED, (string) (int) $s->gpus, $h, $h->addHour(), 'hourly_accrual', $key);
                $n++;
                $busy = $this->busy($s->id, $h);
                if ($busy !== null) {
                    $this->usage->record($sub, self::BUSY, number_format($busy * (int) $s->gpus, 4, '.', ''), $h, $h->addHour(), 'hourly_accrual', "gpubusy:{$sub->id}:".$h->format('Y-m-d\TH'));
                }
            }
        }

        return $n;
    }

    /** Average utilisation (0..1) over the hour across the server's GPUs, or null with no agent samples. */
    private function busy(string $serverId, CarbonImmutable $hour): ?float
    {
        $avg = DB::table('gpu_usage_samples')->where('server_id', $serverId)->where('sampled_at', '>=', $hour)->where('sampled_at', '<', $hour->addHour())->avg('utilization_pct');

        return $avg === null ? null : round(((float) $avg) / 100, 4);
    }
}

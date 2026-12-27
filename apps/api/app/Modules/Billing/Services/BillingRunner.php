<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services;

use App\Modules\Billing\Models\BillingRun;
use App\Modules\Subscriptions\Services\SubscriptionEngine;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The hourly billing pass. Each step runs under a database advisory lock (one runner at a time across
 * servers) and records a billing_runs row per job and UTC hour. Every step is idempotent on its own
 * keys, so a re-run, an overlapping run or a catch-up after downtime does only what is still owed.
 */
final class BillingRunner
{
    public function __construct(
        private readonly UsageBilling $usage,
        private readonly SubscriptionEngine $subscriptions,
        private readonly RecurringInvoices $recurring,
        private readonly Dunning $dunning,
    ) {}

    /** @return array<string, mixed> */
    public function run(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        if (! DB::selectOne('SELECT pg_try_advisory_lock(hashtext(?)) AS ok', ['nelsis:billing-runner'])->ok) {
            return ['skipped' => 'Another billing run is in progress.'];
        }
        try {
            $hour = $now->utc()->format('Y-m-d\TH');
            $results = [];
            foreach ([
                'accrue_hourly' => fn () => $this->usage->accrueHourly($now),
                'apply_schedules' => fn () => $this->subscriptions->applySchedules($now),
                'renewals' => fn () => $this->subscriptions->renewDue($now),
                'usage_invoices' => fn () => $this->usage->invoiceClosedMonths($now),
                'recurring_invoices' => fn () => $this->recurring->runDue($now),
                'dunning' => fn () => $this->dunning->run($now),
            ] as $job => $step) {
                $results[$job] = $this->step($job, $hour, $step);
            }

            return $results;
        } finally {
            DB::selectOne('SELECT pg_advisory_unlock(hashtext(?))', ['nelsis:billing-runner']);
        }
    }

    private function step(string $job, string $period, callable $step): mixed
    {
        $run = BillingRun::query()->firstOrCreate(['job' => $job, 'period_key' => $period], ['status' => 'running', 'started_at' => now()]);
        $run->forceFill(['status' => 'running', 'started_at' => now(), 'error' => null])->save();
        try {
            $result = $step();
            $count = is_int($result) ? $result : (is_array($result) ? (int) array_sum(array_filter($result, 'is_int')) : 0);
            $run->forceFill(['status' => 'completed', 'finished_at' => now(), 'processed' => $run->processed + $count])->save();

            return $result;
        } catch (Throwable $e) {
            Log::error('billing.step_failed', ['job' => $job, 'error' => $e->getMessage()]);
            $run->forceFill(['status' => 'failed', 'finished_at' => now(), 'failures' => $run->failures + 1, 'error' => mb_substr($e->getMessage(), 0, 2000)])->save();

            return ['error' => $e->getMessage()];
        }
    }
}

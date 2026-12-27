<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Services;

use App\Modules\Integrations\Models\IntegrationConnection;
use App\Modules\Integrations\Models\IntegrationHealthCheck;
use App\Modules\Integrations\Models\IntegrationLog;
use App\Modules\Management\Services\SettingsRegistry;

/** Runs scheduled checks on enabled connections that are due, and prunes old logs. */
final class HealthMonitor
{
    public function __construct(private readonly ConnectionTester $tester) {}

    /** @return int number of connections checked */
    public function runDue(): int
    {
        $every = max(1, SettingsRegistry::int('integrations', 'health_interval_minutes'));
        $n = 0;
        IntegrationConnection::query()->with('provider')->where('enabled', true)->whereNotNull('credentials')
            ->where(fn ($q) => $q->whereNull('last_tested_at')->orWhere('last_tested_at', '<=', now()->subMinutes($every)))->get()
            ->each(function (IntegrationConnection $c) use (&$n) {
                if ($c->provider->enabled && $c->provider->health !== null && ($c->provider->linked['module'] ?? null) === null) {
                    $this->tester->run($c, false, 'schedule');
                    $n++;
                }
            });

        return $n;
    }

    public function prune(): int
    {
        $days = max(1, SettingsRegistry::int('integrations', 'log_retention_days'));

        return IntegrationLog::query()->where('created_at', '<', now()->subDays($days))->delete()
            + IntegrationHealthCheck::query()->where('checked_at', '<', now()->subDays($days))->delete();
    }

    /** @return array{checks:int, ok:int, uptime_percent:?float, avg_ms:?int} over the last 24 hours */
    public function summary(IntegrationConnection $c): array
    {
        $rows = IntegrationHealthCheck::query()->where('connection_id', $c->id)->where('checked_at', '>=', now()->subDay())->get(['ok', 'latency_ms']);
        $ok = $rows->where('ok', true);

        return ['checks' => $rows->count(), 'ok' => $ok->count(), 'uptime_percent' => $rows->isEmpty() ? null : round($ok->count() / $rows->count() * 100, 2),
            'avg_ms' => $ok->whereNotNull('latency_ms')->isEmpty() ? null : (int) round($ok->avg('latency_ms'))];
    }
}

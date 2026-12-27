<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Pre-creates monthly partitions of usage_samples (scheduled daily). Idempotent. */
final class CreateUsagePartitions extends Command
{
    protected $signature = 'analytics:partitions {--months=3}';

    protected $description = 'Create upcoming monthly partitions for usage_samples';

    public function handle(): int
    {
        $start = CarbonImmutable::now('UTC')->startOfMonth();
        for ($i = 0; $i <= (int) $this->option('months'); $i++) {
            $from = $start->addMonths($i);
            $to = $from->addMonth();
            $name = 'usage_samples_'.$from->format('Y_m');
            DB::statement(sprintf(
                "CREATE TABLE IF NOT EXISTS %s PARTITION OF usage_samples FOR VALUES FROM ('%s') TO ('%s')",
                $name, $from->toDateTimeString().'+00', $to->toDateTimeString().'+00',
            ));
            $this->line("ok {$name}");
        }

        return self::SUCCESS;
    }
}

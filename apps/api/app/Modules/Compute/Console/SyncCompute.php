<?php

declare(strict_types=1);

namespace App\Modules\Compute\Console;

use App\Modules\Compute\Services\ComputeSync;
use Illuminate\Console\Command;

/** Hourly: read managed servers back from their providers (power, addresses, traffic, metrics). */
final class SyncCompute extends Command
{
    protected $signature = 'nelsis:compute:sync';

    protected $description = 'Read managed servers back from their providers';

    public function handle(ComputeSync $sync): int
    {
        $r = $sync->syncAll();
        $this->info("Synced {$r['synced']} server(s), {$r['failed']} failed.");

        return self::SUCCESS;
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Compute\Console;

use App\Modules\Compute\Services\GpuMetering;
use Illuminate\Console\Command;

/** Hourly: write GPU-hour usage records for servers with GPUs attached. */
final class MeterGpu extends Command
{
    protected $signature = 'nelsis:compute:meter-gpu';

    protected $description = 'Record allocated and busy GPU hours as usage';

    public function handle(GpuMetering $meter): int
    {
        $this->info('Recorded '.$meter->meter().' GPU-hour record(s).');

        return self::SUCCESS;
    }
}

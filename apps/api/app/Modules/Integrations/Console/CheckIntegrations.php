<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Console;

use App\Modules\Integrations\Services\HealthMonitor;
use Illuminate\Console\Command;

final class CheckIntegrations extends Command
{
    protected $signature = 'nelsis:integrations:check';

    protected $description = 'Run health checks on enabled integration connections that are due';

    public function handle(HealthMonitor $monitor): int
    {
        $this->line('checked '.$monitor->runDue());

        return self::SUCCESS;
    }
}

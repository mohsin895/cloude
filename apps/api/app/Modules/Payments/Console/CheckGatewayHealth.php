<?php

declare(strict_types=1);

namespace App\Modules\Payments\Console;

use App\Modules\Payments\Services\GatewayHealth;
use Illuminate\Console\Command;

final class CheckGatewayHealth extends Command
{
    protected $signature = 'nelsis:payments:health';

    protected $description = 'Run the health check of every enabled online payment gateway';

    public function handle(GatewayHealth $health): int
    {
        foreach ($health->checkAll() as $code => $r) {
            $this->line(sprintf('%-14s %-9s %s', $code, $r['status'], $r['detail']));
        }

        return self::SUCCESS;
    }
}

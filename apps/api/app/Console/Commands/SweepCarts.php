<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Orders\Services\OrderMaintenance;
use Illuminate\Console\Command;

final class SweepCarts extends Command
{
    protected $signature = 'nelsis:carts:sweep';

    protected $description = 'Send idle-cart reminders (opted-in customers only) and expire old carts';

    public function handle(OrderMaintenance $maintenance): int
    {
        $r = $maintenance->sweepCarts();
        $this->info("Reminded {$r['reminded']}, abandoned {$r['abandoned']}, deleted {$r['deleted']} guest cart(s).");

        return self::SUCCESS;
    }
}

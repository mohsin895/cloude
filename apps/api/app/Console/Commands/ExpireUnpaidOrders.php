<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Orders\Services\OrderMaintenance;
use Illuminate\Console\Command;

final class ExpireUnpaidOrders extends Command
{
    protected $signature = 'nelsis:orders:expire-unpaid';

    protected $description = 'Cancel orders not paid within their payment window (reported bank transfers wait for staff)';

    public function handle(OrderMaintenance $maintenance): int
    {
        $r = $maintenance->expireUnpaid();
        $this->info("Cancelled {$r['cancelled']} unpaid order(s); {$r['waiting']} waiting for bank transfer verification.");

        return self::SUCCESS;
    }
}

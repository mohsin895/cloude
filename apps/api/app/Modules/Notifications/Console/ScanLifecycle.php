<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Console;

use App\Modules\Notifications\Services\LifecycleNotifications;
use Illuminate\Console\Command;

final class ScanLifecycle extends Command
{
    protected $signature = 'nelsis:notifications:scan';

    protected $description = 'Send service-expiry, renewal and invoice reminders that are due (idempotent)';

    public function handle(LifecycleNotifications $lifecycle): int
    {
        foreach ($lifecycle->scan() as $kind => $n) {
            $this->line(sprintf('%-18s %d', $kind, $n));
        }

        return self::SUCCESS;
    }
}

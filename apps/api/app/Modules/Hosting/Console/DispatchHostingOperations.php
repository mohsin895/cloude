<?php

declare(strict_types=1);

namespace App\Modules\Hosting\Console;

use App\Modules\Hosting\Services\HostingOperations;
use Illuminate\Console\Command;

/** Every minute: re-dispatch operations whose retry time has come (in case a delayed job was lost). */
final class DispatchHostingOperations extends Command
{
    protected $signature = 'nelsis:hosting:dispatch';

    protected $description = 'Dispatch hosting operations that are due for another attempt';

    public function handle(HostingOperations $ops): int
    {
        $this->info('Dispatched '.$ops->dispatchDue().' operations.');

        return self::SUCCESS;
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Compute\Console;

use App\Modules\Compute\Services\ComputeOperations;
use Illuminate\Console\Command;

/** Every minute: re-dispatch operations whose retry or poll time has come (in case a delayed job was lost). */
final class DispatchComputeOperations extends Command
{
    protected $signature = 'nelsis:compute:dispatch';

    protected $description = 'Dispatch compute operations that are due for another attempt or poll';

    public function handle(ComputeOperations $ops): int
    {
        $this->info('Dispatched '.$ops->dispatchDue().' operations.');

        return self::SUCCESS;
    }
}

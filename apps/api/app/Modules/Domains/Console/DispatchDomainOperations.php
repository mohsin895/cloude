<?php

declare(strict_types=1);

namespace App\Modules\Domains\Console;

use App\Modules\Domains\Services\DomainOperations;
use Illuminate\Console\Command;

/** Every minute: re-dispatch domain operations whose retry or poll time has come (a delayed job may have been lost). */
final class DispatchDomainOperations extends Command
{
    protected $signature = 'nelsis:domains:dispatch';

    protected $description = 'Dispatch domain operations that are due for another attempt or poll';

    public function handle(DomainOperations $ops): int
    {
        $this->info('Dispatched '.$ops->dispatchDue().' operations.');

        return self::SUCCESS;
    }
}

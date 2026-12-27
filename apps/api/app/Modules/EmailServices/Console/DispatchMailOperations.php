<?php

declare(strict_types=1);

namespace App\Modules\EmailServices\Console;

use App\Modules\EmailServices\Services\MailOperations;
use Illuminate\Console\Command;

/** Every minute: re-dispatch mail operations whose retry or poll time has come (a delayed job may have been lost). */
final class DispatchMailOperations extends Command
{
    protected $signature = 'nelsis:email:dispatch';

    protected $description = 'Dispatch mail platform operations that are due for another attempt or poll';

    public function handle(MailOperations $ops): int
    {
        $this->info('Dispatched '.$ops->dispatchDue().' operations.');

        return self::SUCCESS;
    }
}

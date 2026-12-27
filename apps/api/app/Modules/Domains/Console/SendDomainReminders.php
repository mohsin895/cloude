<?php

declare(strict_types=1);

namespace App\Modules\Domains\Console;

use App\Modules\Domains\Services\DomainReminders;
use Illuminate\Console\Command;

final class SendDomainReminders extends Command
{
    protected $signature = 'nelsis:domains:remind';

    protected $description = 'Send domain expiry reminders (60, 30, 14, 7, 1 days and after expiry)';

    public function handle(DomainReminders $reminders): int
    {
        $this->info('Sent '.$reminders->run().' reminders.');

        return self::SUCCESS;
    }
}

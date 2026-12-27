<?php

declare(strict_types=1);

namespace App\Modules\EmailServices\Console;

use App\Modules\EmailServices\Services\MailSync;
use Illuminate\Console\Command;

/** Every 15 minutes: read domains, mailboxes, usage, queue and quarantine from each mail platform, and re-check DNS. */
final class SyncMail extends Command
{
    protected $signature = 'nelsis:email:sync';

    protected $description = 'Synchronise mail domains, mailboxes and usage from the mail platforms';

    public function handle(MailSync $sync): int
    {
        $r = $sync->run();
        $this->info(json_encode($r));

        return self::SUCCESS;
    }
}

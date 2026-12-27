<?php

declare(strict_types=1);

namespace App\Modules\Management\Console;

use App\Modules\Management\Services\ApprovalWorkflow;
use Illuminate\Console\Command;

final class ExpireApprovals extends Command
{
    protected $signature = 'nelsis:approvals:expire';

    protected $description = 'Mark approval requests that nobody decided in time as expired';

    public function handle(ApprovalWorkflow $workflow): int
    {
        $this->info('Expired '.$workflow->expireStale().' request(s).');

        return self::SUCCESS;
    }
}

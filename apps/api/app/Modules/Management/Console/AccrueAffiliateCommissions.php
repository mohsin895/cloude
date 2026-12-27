<?php

declare(strict_types=1);

namespace App\Modules\Management\Console;

use App\Modules\Management\Services\AffiliateCommissions;
use Illuminate\Console\Command;

final class AccrueAffiliateCommissions extends Command
{
    protected $signature = 'nelsis:affiliates:accrue';

    protected $description = 'Record pending commissions for paid orders of referred organisations (safe to repeat)';

    public function handle(AffiliateCommissions $commissions): int
    {
        $this->info('Recorded '.$commissions->accrue().' commission(s).');

        return self::SUCCESS;
    }
}

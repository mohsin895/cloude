<?php

declare(strict_types=1);

namespace App\Modules\Compute\Console;

use App\Modules\Compute\Services\ComputeSecrets;
use App\Modules\Compute\Services\ComputeSync;
use Illuminate\Console\Command;

/** Daily: drop old monitoring samples and erase one-time secrets that were never collected. */
final class PruneCompute extends Command
{
    protected $signature = 'nelsis:compute:prune';

    protected $description = 'Delete old samples and expired one-time secrets';

    public function handle(ComputeSync $sync, ComputeSecrets $secrets): int
    {
        $this->info('Pruned '.$sync->prune().' sample(s), erased '.$secrets->purgeExpired().' secret(s).');

        return self::SUCCESS;
    }
}

<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Core\Support\ProductionGuard;
use Illuminate\Console\Command;

final class Preflight extends Command
{
    protected $signature = 'nelsis:preflight {--strict : Treat warnings as failures}';

    protected $description = 'Check the configuration for development leftovers before a deploy (never prints secret values)';

    public function handle(): int
    {
        $r = ProductionGuard::inspect(app('config'));
        foreach ($r['errors'] as $m) {
            $this->error("FAIL  $m");
        }
        foreach ($r['warnings'] as $m) {
            $this->warn("WARN  $m");
        }
        if ($r['errors'] === [] && ($r['warnings'] === [] || ! $this->option('strict'))) {
            $this->info('Preflight passed'.($r['warnings'] ? ' with '.count($r['warnings']).' warning(s).' : '.'));

            return self::SUCCESS;
        }

        return self::FAILURE;
    }
}

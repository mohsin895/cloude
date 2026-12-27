<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Billing\Services\BillingRunner;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

final class RunBilling extends Command
{
    protected $signature = 'nelsis:billing:run {--at= : Run as if it were this time (UTC, ISO 8601) — for catch-up and testing}';

    protected $description = 'Hourly billing pass: hourly accrual, schedules, renewals, usage and recurring invoices, late-payment handling';

    public function handle(BillingRunner $runner): int
    {
        $at = $this->option('at') ? CarbonImmutable::parse((string) $this->option('at'))->utc() : null;
        if ($at && $at->isFuture()) {
            $this->error('--at cannot be in the future: that would issue invoices early.');

            return self::FAILURE;
        }
        $this->line((string) json_encode($runner->run($at), JSON_PRETTY_PRINT));

        return self::SUCCESS;
    }
}

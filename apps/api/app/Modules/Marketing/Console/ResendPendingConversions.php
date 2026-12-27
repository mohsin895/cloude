<?php

declare(strict_types=1);

namespace App\Modules\Marketing\Console;

use App\Modules\Marketing\Jobs\SendAdConversion;
use App\Modules\Marketing\Models\AdConversion;
use Illuminate\Console\Command;

/** Re-queues conversions that are still pending after 10 minutes (queue outage, worker crash) and gives up on those older than 3 days. */
final class ResendPendingConversions extends Command
{
    protected $signature = 'ads:resend-pending';

    protected $description = 'Re-queue server-side conversions that are still pending';

    public function handle(): int
    {
        $expired = AdConversion::query()->where('status', 'pending')->where('created_at', '<', now()->subDays(3))->update(['status' => 'failed', 'last_error' => 'expired after 3 days']);
        $n = 0;
        AdConversion::query()->where('status', 'pending')->where('created_at', '<', now()->subMinutes(10))->where('created_at', '>=', now()->subDays(3))
            ->orderBy('created_at')->limit(500)->each(function (AdConversion $c) use (&$n) {
                SendAdConversion::dispatch($c->id);
                $n++;
            });
        $this->info("re-queued {$n}, expired {$expired}");

        return self::SUCCESS;
    }
}

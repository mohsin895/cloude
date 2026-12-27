<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Jobs;

use App\Modules\Orders\Services\Fulfilment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Runs one provisioning job through its adapter. Retries with backoff; a job never runs twice at once. */
final class RunProvisioningJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 300];

    public int $timeout = 300;

    public function __construct(public readonly string $jobId)
    {
        $this->onQueue('provisioning');
    }

    public function handle(Fulfilment $fulfilment): void
    {
        $fulfilment->run($this->jobId);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Compute\Jobs;

use App\Modules\Compute\Services\ComputeOperations;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** One tick of one compute operation. Polls and retries are scheduled by ComputeOperations itself, so the job runs once. */
final class RunComputeOperation implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 240;

    public function __construct(public readonly string $operationId)
    {
        $this->onQueue('provisioning');
    }

    public function handle(ComputeOperations $operations): void
    {
        $operations->run($this->operationId);
    }
}

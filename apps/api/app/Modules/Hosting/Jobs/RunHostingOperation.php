<?php

declare(strict_types=1);

namespace App\Modules\Hosting\Jobs;

use App\Modules\Hosting\Services\HostingOperations;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** Runs one hosting operation. Retries are scheduled by HostingOperations itself, so the job runs once. */
final class RunHostingOperation implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public readonly string $operationId)
    {
        $this->onQueue('provisioning');
    }

    public function handle(HostingOperations $operations): void
    {
        $operations->run($this->operationId);
    }
}

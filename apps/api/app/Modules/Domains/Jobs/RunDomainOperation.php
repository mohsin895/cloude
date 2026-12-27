<?php

declare(strict_types=1);

namespace App\Modules\Domains\Jobs;

use App\Modules\Domains\Services\DomainOperations;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** One tick of one domain operation. Polls and retries are scheduled by DomainOperations itself. */
final class RunDomainOperation implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 180;

    public function __construct(public readonly string $operationId)
    {
        $this->onQueue('provisioning');
    }

    public function handle(DomainOperations $operations): void
    {
        $operations->run($this->operationId);
    }
}

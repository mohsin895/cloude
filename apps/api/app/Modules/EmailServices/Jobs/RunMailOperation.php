<?php

declare(strict_types=1);

namespace App\Modules\EmailServices\Jobs;

use App\Modules\EmailServices\Services\MailOperations;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** One tick of one mail platform operation. Polls and retries are scheduled by MailOperations itself. */
final class RunMailOperation implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 180;

    public function __construct(public readonly string $operationId)
    {
        $this->onQueue('provisioning');
    }

    public function handle(MailOperations $operations): void
    {
        $operations->run($this->operationId);
    }
}

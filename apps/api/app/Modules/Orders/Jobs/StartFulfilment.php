<?php

declare(strict_types=1);

namespace App\Modules\Orders\Jobs;

use App\Modules\Orders\Services\Fulfilment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Creates services and provisioning jobs for a paid order. Safe to run twice: it only acts on a paid order. */
final class StartFulfilment implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300, 900];

    public int $timeout = 120;

    public function __construct(public readonly string $orderId)
    {
        $this->onQueue('provisioning');
    }

    public function uniqueId(): string
    {
        return $this->orderId;
    }

    public function handle(Fulfilment $fulfilment): void
    {
        $fulfilment->start($this->orderId);
    }
}

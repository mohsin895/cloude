<?php

declare(strict_types=1);

namespace App\Modules\Payments\Jobs;

use App\Modules\Payments\Services\RefundService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Sends one approved refund to the payment provider (or asks about it). Idempotent: see RefundService::executeProvider. */
final class ExecuteProviderRefund implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1; // retries are the scheduler's job, with the refund's own idempotency key

    public int $timeout = 60;

    public function __construct(public readonly string $refundId)
    {
        $this->onQueue('payments');
    }

    public function handle(RefundService $refunds): void
    {
        $refunds->executeProvider($this->refundId);
    }
}

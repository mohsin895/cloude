<?php

declare(strict_types=1);

namespace App\Modules\Payments\Console;

use App\Modules\Payments\Jobs\ExecuteProviderRefund;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Services\PaymentService;
use Illuminate\Console\Command;

/**
 * Catches what a lost return or notification leaves behind: asks the provider about open online payments,
 * closes the ones nobody finished, and chases refunds that are still processing. Every outcome goes through the
 * same verification as a notification, so this can only confirm what the provider itself says.
 */
final class ReconcilePayments extends Command
{
    protected $signature = 'nelsis:payments:reconcile {--limit=200}';

    protected $description = 'Ask payment providers about open payments and processing refunds';

    public function handle(PaymentService $payments): int
    {
        $stats = $payments->reconcilePending((int) $this->option('limit'));
        $refunds = Refund::query()->where('status', 'processing')->where('needs_review', false)->where('attempts', '<', 50)->orderBy('updated_at')->limit(100)->pluck('id');
        foreach ($refunds as $id) {
            ExecuteProviderRefund::dispatch($id);
        }
        $this->info(sprintf('Payments: %d checked, %d resolved, %d abandoned, %d errors. Refunds chased: %d.', $stats['checked'], $stats['resolved'], $stats['abandoned'], $stats['errors'], $refunds->count()));

        return self::SUCCESS;
    }
}

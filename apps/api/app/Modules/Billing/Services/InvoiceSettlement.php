<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services;

use App\Modules\Billing\Models\Invoice;
use App\Modules\Subscriptions\Services\SubscriptionEngine;

/** Follow-up after a non-order invoice is fully paid (order invoices continue to fulfilment instead). */
final class InvoiceSettlement
{
    public function __construct(private readonly SubscriptionEngine $subscriptions) {}

    public function paid(string $invoiceId): void
    {
        $invoice = Invoice::query()->find($invoiceId);
        if (! $invoice || $invoice->status !== 'paid') {
            return;
        }
        if ($invoice->subscription_id) {
            $this->subscriptions->invoicePaid($invoice);
        }
    }
}

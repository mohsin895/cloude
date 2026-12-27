<?php

declare(strict_types=1);

namespace App\Modules\Billing\Services;

use App\Core\Exceptions\ApiException;
use App\Core\Support\Money\MoneyMath;
use App\Modules\Billing\Models\BillingEntity;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Companies\Models\Organization;
use App\Modules\Orders\Models\Order;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;

/**
 * Issues the invoice for a new order and posts it to the ledger (receivable against revenue and tax
 * payable), and voids it with a reversing entry when an unpaid order is cancelled.
 */
final class OrderInvoicer
{
    public function __construct(private readonly InvoiceService $invoices) {}

    public static function entity(): BillingEntity
    {
        $prefix = (string) config('nelsis.orders.billing_entity', '');
        $query = BillingEntity::query()->where('active', true)->where('invoice_prefix', '!=', 'DEMO');
        $entity = $prefix !== '' ? $query->where('invoice_prefix', $prefix)->first() : ($query->count() === 1 ? $query->first() : null);

        return $entity ?? throw ApiException::make('billing.not_configured',
            'Online ordering is not available yet because the company billing details have not been set up. Please contact sales.', 503);
    }

    /**
     * Draft with the order's own priced lines (taxes as quoted at checkout), then issue through
     * InvoiceService, which numbers it, posts it and makes it immutable. The order confirmation email
     * covers delivery, so the invoice email is not sent separately.
     */
    public function issue(Order $order): Invoice
    {
        $org = Organization::query()->findOrFail($order->organization_id);
        $invoice = $this->invoices->draft($org, $order->currency, ['kind' => 'order', 'order_id' => $order->id, 'idempotency_key' => 'order:'.$order->id]);
        if ($invoice->status !== 'draft') {
            return $invoice;
        }
        $invoice->forceFill(['billing_address' => $order->billing_address + ['name' => $order->company['name'] ?? $order->contact['name'] ?? null, 'tax_id' => $order->company['tax_id'] ?? null]])->save();
        $cur = $order->currency;
        foreach ($order->items()->get() as $item) {
            $net = $item->total->minus($item->tax);
            $kind = $item->kind === 'service' ? (string) DB::table('plans as pl')->join('products as p', 'p.id', '=', 'pl.product_id')->where('pl.id', $item->plan_id)->value('p.kind') : 'domain';
            $invoice->lines()->create([
                'kind' => $item->kind === 'service' ? 'plan' : 'domain', 'description' => $item->description, 'quantity' => (string) $item->quantity, 'currency' => $cur,
                'unit_amount' => MoneyMath::toDecimalString(MoneyMath::rounded($net->dividedBy($item->quantity, RoundingMode::HalfUp))),
                'tax_rate_percent' => (string) ($item->lines[0]['tax_rate_percent'] ?? '0'), 'tax_name' => $item->tax->isPositive() ? (collect($item->lines)->firstWhere('kind', 'tax')['label'] ?? 'Tax') : null,
                'tax_amount' => MoneyMath::toDecimalString($item->tax), 'total' => MoneyMath::toDecimalString($item->total),
                'revenue_account' => InvoiceService::REVENUE[$kind] ?? '4300',
            ]);
        }

        return $this->invoices->issue($invoice, $order->payment_due_at, deliver: false);
    }

    /** Void an unpaid order invoice (reversing ledger entry). Paid amounts must be refunded instead. */
    public function void(Invoice $invoice): void
    {
        if (in_array($invoice->status, ['void', 'paid', 'refunded'], true) || $invoice->amount_paid->isPositive()) {
            return;
        }
        $this->invoices->void($invoice, 'Order cancelled');
    }
}

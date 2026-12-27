<?php

declare(strict_types=1);

namespace App\Modules\Orders\Services;

use App\Modules\Orders\Models\Order;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * One ordered timeline for an order, assembled from the records each stage already writes: order history, payments,
 * invoices, the ledger, provisioning, subscriptions and notifications. Read-only. Staff use it to answer "what
 * happened to this order" and the lifecycle test uses it to prove no stage goes unrecorded.
 *
 * Each stage reports `recorded` = true only when a database row proves it; nothing is inferred from a status label.
 */
final class OrderTrace
{
    /** @return array{order: array<string, mixed>, stages: list<array<string, mixed>>, timeline: list<array<string, mixed>>, reconciliation: array<string, mixed>} */
    public function for(Order $order): array
    {
        $id = $order->id;
        $payments = DB::table('payments')->where('order_id', $id)->orderBy('created_at')->get();
        $paid = $payments->where('status', 'succeeded');
        $invoices = DB::table('invoices')->where('order_id', $id)->orderBy('created_at')->get();
        $services = DB::table('order_item_services')->join('order_items', 'order_items.id', '=', 'order_item_services.order_item_id')
            ->where('order_items.order_id', $id)->pluck('order_item_services.service_id');
        $jobs = DB::table('provisioning_jobs')->whereIn('service_id', $services)->orderBy('created_at')->get();
        $subs = DB::table('subscriptions')->whereIn('service_id', $services)->get();
        $ledger = DB::table('ledger_transactions')->whereIn('idempotency_key', $paid->map(fn ($p) => 'payment.received:'.$p->id))->get();
        $history = DB::table('order_status_history')->where('order_id', $id)->orderBy('created_at')->orderBy('id')->get();
        $mail = DB::table('notifications')->where('data', 'like', '%'.$id.'%')->count();
        $cancelled = $history->contains('to_status', 'cancelled');
        $reached = fn (string $s) => $history->contains('to_status', $s);

        $stages = [
            ['stage' => 'order', 'recorded' => true, 'detail' => 'Order '.$order->number],
            ['stage' => 'payment', 'recorded' => $payments->isNotEmpty(), 'detail' => $payments->count().' attempt(s), '.$paid->count().' confirmed'],
            ['stage' => 'verification', 'recorded' => $paid->every(fn ($p) => $p->verified_at !== null && $p->gateway_txn_id !== null) && $paid->isNotEmpty(), 'detail' => 'Confirmed by the provider, not the browser redirect'],
            ['stage' => 'invoice', 'recorded' => $invoices->isNotEmpty(), 'detail' => $invoices->pluck('number')->implode(', ')],
            ['stage' => 'ledger', 'recorded' => $ledger->count() === $paid->count() && $paid->isNotEmpty(), 'detail' => $ledger->count().' posting(s)'],
            ['stage' => 'provisioning', 'recorded' => $jobs->isNotEmpty() || $reached('provisioning'), 'detail' => $jobs->count().' job(s)'],
            ['stage' => 'activation', 'recorded' => $reached('active') || $services->isNotEmpty() && DB::table('services')->whereIn('id', $services)->where('status', 'active')->exists(), 'detail' => 'Service active'],
            ['stage' => 'subscription', 'recorded' => $subs->isNotEmpty(), 'detail' => $subs->count().' subscription(s)'],
            ['stage' => 'notification', 'recorded' => $mail > 0, 'detail' => $mail.' notification(s)'],
            ['stage' => 'cancellation', 'recorded' => $cancelled, 'detail' => $cancelled ? 'Order cancelled' : 'Not cancelled'],
        ];

        /** @var Collection<int, array<string, mixed>> $t */
        $t = collect();
        foreach ($history as $h) {
            $t->push(['at' => $h->created_at, 'source' => 'order', 'what' => "Order {$h->from_status} → {$h->to_status}"]);
        }
        foreach ($payments as $p) {
            $t->push(['at' => $p->created_at, 'source' => 'payment', 'what' => "Payment {$p->reference} {$p->status} ({$p->currency} {$p->amount})"]);
        }
        foreach ($invoices as $i) {
            $t->push(['at' => $i->issued_at ?? $i->created_at, 'source' => 'invoice', 'what' => "Invoice {$i->number} {$i->status} ({$i->currency} {$i->total})"]);
        }
        foreach ($ledger as $l) {
            $t->push(['at' => $l->occurred_at, 'source' => 'ledger', 'what' => $l->type.' '.$l->currency]);
        }
        foreach ($jobs as $j) {
            $t->push(['at' => $j->created_at, 'source' => 'provisioning', 'what' => "{$j->action} {$j->status}"]);
        }
        foreach (DB::table('subscription_events')->whereIn('subscription_id', $subs->pluck('id'))->get() as $e) {
            $t->push(['at' => $e->created_at, 'source' => 'subscription', 'what' => $e->type]);
        }
        foreach (DB::table('refunds')->where('order_id', $id)->get() as $r) {
            $t->push(['at' => $r->created_at, 'source' => 'refund', 'what' => "Refund {$r->status} ({$r->currency} {$r->amount})"]);
        }

        return [
            'order' => ['id' => $id, 'number' => $order->number, 'status' => $order->status, 'currency' => $order->currency, 'total' => (string) $order->total],
            'stages' => $stages,
            'timeline' => $t->sortBy('at')->values()->all(),
            'reconciliation' => $this->reconcile($order, $paid, $invoices),
        ];
    }

    /**
     * Money agrees across the payment, the invoice allocation and the ledger. Amounts are compared as decimal strings
     * through PostgreSQL numeric, never floats.
     *
     * @return array<string, mixed>
     */
    private function reconcile(Order $order, Collection $paid, Collection $invoices): array
    {
        $ids = $paid->pluck('id');
        $q = fn (string $sql, array $b) => (string) DB::selectOne($sql, $b)->v;
        $confirmed = $ids->isEmpty() ? '0' : $q('select coalesce(sum(amount),0)::text v from payments where id = any(?::char(26)[])', ['{'.$ids->implode(',').'}']);
        $allocated = $ids->isEmpty() ? '0' : $q('select coalesce(sum(amount),0)::text v from payment_allocations where payment_id = any(?::char(26)[])', ['{'.$ids->implode(',').'}']);
        $refunded = $q("select coalesce(sum(amount),0)::text v from refunds where order_id = ? and status in ('succeeded','processed','sent','completed')", [$order->id]);
        $invoiceTotal = $q("select coalesce(sum(total),0)::text v from invoices where order_id = ? and status <> 'void'", [$order->id]);
        $invoicePaid = $q("select coalesce(sum(amount_paid),0)::text v from invoices where order_id = ? and status <> 'void'", [$order->id]);

        $same = fn (string $a, string $b) => BigDecimal::of($a)->isEqualTo(BigDecimal::of($b));

        return [
            'confirmed_payments' => $confirmed, 'allocated_to_invoices' => $allocated, 'invoice_total' => $invoiceTotal,
            'invoice_amount_paid' => $invoicePaid, 'refunded' => $refunded, 'currency' => $order->currency,
            'payments_equal_allocations' => $same($confirmed, $allocated),
            'allocations_equal_invoice_paid' => $same($allocated, $invoicePaid),
        ];
    }
}

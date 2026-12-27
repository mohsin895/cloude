<?php

declare(strict_types=1);

namespace App\Modules\Payments\Services;

use App\Core\Exceptions\ApiException;
use App\Core\Support\Money\MoneyMath;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Services\InvoiceService;
use App\Modules\Billing\Services\LedgerPoster;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderStateMachine;
use App\Modules\Payments\Gateways\RefundsViaProvider;
use App\Modules\Payments\Jobs\ExecuteProviderRefund;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Provisioning\Models\ProvisioningJob;
use App\Modules\Wallets\Models\Wallet;
use Brick\Math\RoundingMode;
use Brick\Money\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Refunds need two people: one with refunds.request asks, a different one with refunds.approve decides.
 * Nothing is sent to a provider automatically. A refund to the account balance is posted on approval;
 * a refund to the original method is marked done only when staff record the provider's or bank's
 * reference after sending it. When everything paid has been refunded the order becomes refunded,
 * services not yet active are cancelled and active ones get a termination job for staff.
 */
final class RefundService
{
    public function __construct(private readonly LedgerPoster $ledger, private readonly OrderStateMachine $states) {}

    public function request(?Order $order, Payment $payment, int $amountMinor, string $reason, string $destination, StaffUser $staff): Refund
    {
        return DB::transaction(function () use ($order, $payment, $amountMinor, $reason, $destination, $staff) {
            $p = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($p->order_id !== $order?->id || ! $p->invoice_id || ! in_array($p->status, ['succeeded', 'partially_refunded'], true)) {
                throw ApiException::make('refund.payment_invalid', 'Only confirmed payments on this order can be refunded.', 422);
            }
            $amount = MoneyMath::fromMinor($amountMinor, $p->currency);
            if (! $amount->isPositive() || $amount->isGreaterThan($this->refundable($p))) {
                throw ApiException::make('refund.amount', 'The refund is more than what is left to refund on this payment ('.$p->currency.' '.$this->refundable($p)->getAmount().').', 422);
            }
            $refund = Refund::query()->create([
                'payment_id' => $p->id, 'order_id' => $order?->id, 'currency' => $p->currency, 'amount' => MoneyMath::toDecimalString($amount),
                'status' => 'requested', 'reason' => $reason, 'destination' => $p->method === 'wallet' ? 'wallet' : $destination,
                'requested_by_type' => $staff->getMorphClass(), 'requested_by_id' => $staff->id,
            ]);
            $this->event($order?->id, 'refund.requested', "Refund of {$p->currency} {$amount->getAmount()} requested: {$reason}", ['refund_id' => $refund->id], true, $staff);

            return $refund;
        });
    }

    public function approve(Refund $refund, StaffUser $staff, ?string $note): Refund
    {
        return DB::transaction(function () use ($refund, $staff, $note) {
            $r = $this->lockOpen($refund, ['requested']);
            if ($r->requested_by_type === $staff->getMorphClass() && $r->requested_by_id === $staff->id) {
                throw ApiException::make('refund.four_eyes', 'A refund must be approved by someone other than the person who requested it.', 403);
            }
            $p = Payment::query()->whereKey($r->payment_id)->lockForUpdate()->firstOrFail();
            if ($r->amount->isGreaterThan($this->refundable($p, $r->id))) {
                throw ApiException::make('refund.amount', 'Other refunds on this payment leave less than this amount to refund.', 409);
            }
            $r->forceFill(['status' => 'approved', 'approved_by' => $staff->id, 'approved_at' => now(), 'decision_note' => $note])->save();
            $this->event($r->order_id, 'refund.approved', 'Refund approved.', ['refund_id' => $r->id], true, $staff);
            if ($r->destination === 'wallet') {
                $this->settle($r, $p, null, $staff);
            } elseif ($this->providerCanRefund($p)) {
                // The provider's API sends the money. A queued job does it, once, with the refund's own idempotency key.
                $r->forceFill(['status' => 'processing', 'idempotency_key' => $r->idempotency_key ?? 'refund:'.$r->id])->save();
                DB::afterCommit(fn () => ExecuteProviderRefund::dispatch($r->id));
            }

            return $r->refresh();
        });
    }

    public function reject(Refund $refund, StaffUser $staff, string $note): Refund
    {
        return DB::transaction(function () use ($refund, $staff, $note) {
            $r = $this->lockOpen($refund, ['requested', 'approved', 'failed']);
            $r->forceFill(['status' => 'rejected', 'decision_note' => $note])->save();
            $this->event($r->order_id, 'refund.rejected', 'Refund rejected: '.$note, ['refund_id' => $r->id], true, $staff);

            return $r;
        });
    }

    /** Staff sent the money through the provider or bank and record its reference. */
    public function markSent(Refund $refund, StaffUser $staff, string $reference): Refund
    {
        return DB::transaction(function () use ($refund, $staff, $reference) {
            $r = $this->lockOpen($refund, ['approved', 'failed', 'processing']);
            if ($r->status === 'processing' && ! $r->needs_review) {
                throw ApiException::make('refund.state', 'This refund is being sent through the payment provider. If it cannot complete, it will be held for you.', 409);
            }
            if ($r->destination !== 'original_method') {
                throw ApiException::make('refund.state', 'This refund was credited to the account balance.', 409);
            }
            $p = Payment::query()->whereKey($r->payment_id)->lockForUpdate()->firstOrFail();
            $this->settle($r, $p, $reference, $staff);

            return $r->refresh();
        });
    }

    /** True when this payment's provider can send refunds by API and refunds are switched on for it. */
    public function providerCanRefund(Payment $p): bool
    {
        $gateway = $p->paymentGateway()->first();

        return $gateway !== null && $gateway->supports_refunds && app(GatewayRegistry::class)->driver($gateway) instanceof RefundsViaProvider;
    }

    /**
     * Send (or re-send) a refund to the provider, or ask about one that is still processing. Safe to call twice:
     * it only acts on a processing refund, one at a time, and an unclear answer from a provider whose requests
     * are not idempotent is never re-sent — it is held for staff instead.
     */
    public function executeProvider(string $refundId): void
    {
        /** @var Refund|null $refund */
        $refund = DB::transaction(function () use ($refundId) {
            $r = Refund::query()->whereKey($refundId)->lockForUpdate()->first();
            if (! $r || $r->status !== 'processing' || $r->needs_review) {
                return null;
            }
            $r->forceFill(['attempts' => $r->attempts + 1])->save();

            return $r;
        });
        if (! $refund) {
            return;
        }
        $p = Payment::query()->findOrFail($refund->payment_id);
        $gateway = $p->paymentGateway()->firstOrFail();
        $driver = app(GatewayRegistry::class)->driver($gateway);
        if (! $driver instanceof RefundsViaProvider) {
            $refund->forceFill(['status' => 'approved', 'failure_reason' => 'This payment method cannot refund through its API.'])->save();

            return;
        }
        try {
            $result = $refund->gateway_ref ? $driver->refundStatus($p, $gateway, $refund) : $driver->refund($p, $gateway, $refund);
        } catch (\Throwable $e) {
            Log::warning('refund.provider_unclear', ['refund' => $refund->id, 'error' => $e->getMessage()]);
            if (! $driver->refundIsIdempotent() && ! $refund->gateway_ref) {
                // We do not know whether the provider took the request, and sending it again could refund twice.
                $refund->forceFill(['needs_review' => true, 'failure_reason' => 'The provider’s answer was lost. Check the provider’s dashboard before sending this again.'])->save();
            }

            return; // idempotent providers: the scheduled reconciliation asks again with the same key
        }

        DB::transaction(function () use ($refund, $result) {
            $r = Refund::query()->whereKey($refund->id)->lockForUpdate()->firstOrFail();
            if ($r->status !== 'processing') {
                return;
            }
            $p = Payment::query()->whereKey($r->payment_id)->lockForUpdate()->firstOrFail();
            $r->forceFill(['gateway_status' => $result['status'], 'gateway_response' => $result['raw'] ?? null, 'gateway_ref' => $result['ref'] ?: $r->gateway_ref])->save();
            $staff = StaffUser::query()->find($r->approved_by);
            if ($result['status'] === 'succeeded' && $staff) {
                $this->settle($r, $p, $r->gateway_ref, $staff);
            } elseif ($result['status'] === 'failed') {
                $r->forceFill(['status' => 'failed', 'failure_reason' => $result['reason'] ?? 'The provider did not complete the refund.'])->save();
                if ($staff) {
                    $this->event($r->order_id, 'refund.failed', 'Refund failed at the payment provider: '.($result['reason'] ?? 'no reason given'), ['refund_id' => $r->id], true, $staff);
                }
            }
        });
    }

    /** Staff retry a refund the provider refused (after fixing the cause), or hand it back to the manual path. */
    public function retryProvider(Refund $refund, StaffUser $staff): Refund
    {
        $r = DB::transaction(function () use ($refund) {
            $r = $this->lockOpen($refund, ['failed']);
            $r->forceFill(['status' => 'processing', 'failure_reason' => null, 'needs_review' => false, 'gateway_ref' => null, 'idempotency_key' => 'refund:'.$r->id.':'.($r->attempts + 1)])->save();

            return $r;
        });
        DB::afterCommit(fn () => ExecuteProviderRefund::dispatch($r->id));

        return $r->refresh();
    }

    private function settle(Refund $r, Payment $p, ?string $reference, StaffUser $staff): void
    {
        $order = $r->order_id ? Order::query()->whereKey($r->order_id)->lockForUpdate()->firstOrFail() : null;
        /** @var Invoice $basis */
        $basis = Invoice::query()->whereKey($p->invoice_id)->lockForUpdate()->firstOrFail();
        $taxShare = MoneyMath::of(MoneyMath::toDecimalString($basis->total->isPositive()
            ? MoneyMath::rounded($basis->tax_total->multipliedBy($r->amount->getAmount(), RoundingMode::HalfUp)->dividedBy($basis->total->getAmount(), RoundingMode::HalfUp))
            : MoneyMath::zero($r->currency)), $r->currency);
        $lines = [['account' => '4900', 'debit' => $r->amount->minus($taxShare)]];
        if ($taxShare->isPositive()) {
            $lines[] = ['account' => '2200', 'debit' => $taxShare];
        }
        if ($r->destination === 'wallet') {
            $wallet = Wallet::query()->where(['organization_id' => $p->organization_id, 'currency' => $p->currency])->lockForUpdate()->first()
                ?? Wallet::query()->create(['organization_id' => $p->organization_id, 'currency' => $p->currency, 'balance' => '0', 'status' => 'active']);
            $lines[] = ['account' => '2000', 'credit' => $r->amount, 'wallet_id' => $wallet->id];
            $wallet->forceFill(['balance' => MoneyMath::toDecimalString($wallet->balance->plus($r->amount))])->save();
        } else {
            $lines[] = ['account' => $p->verification_method === 'staff' ? '1010' : '1000', 'credit' => $r->amount];
        }
        $lines = array_values(array_filter($lines, fn ($l) => ($l['debit'] ?? $l['credit'])->isPositive()));
        $this->ledger->post('refund.paid', $r->currency, $lines, 'refund.paid:'.$r->id, 'Refund for '.($order ? 'order '.$order->number : 'invoice '.$basis->number), $r, $p->organization_id);

        $r->forceFill(['status' => 'succeeded', 'gateway_ref' => $reference, 'processed_at' => now()])->save();
        $left = $this->refundable($p, settledOnly: true);
        $p->forceFill(['status' => $left->isZero() ? 'refunded' : 'partially_refunded'])->save();
        $this->event($order?->id, 'refund.paid', "Refund of {$r->currency} {$r->amount->getAmount()} ".($r->destination === 'wallet' ? 'credited to your account balance.' : 'sent to your original payment method.'), ['refund_id' => $r->id], false, $staff);

        // The correction document for the invoice (its ledger entries are the refund's, posted above).
        app(InvoiceService::class)->creditNote($basis, MoneyMath::toMinor($r->amount), 'Refund: '.$r->reason, 'refund', $staff, 'refund', $r->id, 'refund:'.$r->id);
        $invoicePayments = Payment::query()->where('invoice_id', $basis->id)->whereIn('status', ['succeeded', 'partially_refunded', 'refunded'])->get();
        if ($basis->status === 'paid' && $invoicePayments->isNotEmpty() && $invoicePayments->every(fn (Payment $x) => $x->status === 'refunded')) {
            Invoice::query()->whereKey($basis->id)->update(['status' => 'refunded', 'updated_at' => now()]);
        }
        if (! $order) {
            return;
        }

        $paid = Payment::query()->where('order_id', $order->id)->whereIn('status', ['succeeded', 'partially_refunded', 'refunded'])->get();
        $fully = $paid->isNotEmpty() && $paid->every(fn (Payment $x) => $x->status === 'refunded');
        if ($fully && OrderStateMachine::can($order->status, 'refunded')) {
            $this->states->transition($order, 'refunded', $staff, 'Fully refunded', manual: true);
            foreach ($order->items()->get() as $item) {
                foreach ($item->services()->get() as $service) {
                    if (in_array($service->status, ['pending', 'provisioning', 'failed'], true)) {
                        $service->forceFill(['status' => 'cancelled'])->save();
                    } elseif (in_array($service->status, ['active', 'suspended'], true)) {
                        ProvisioningJob::query()->firstOrCreate(['idempotency_key' => 'service:'.$service->id.':terminate:refund'], [
                            'service_id' => $service->id, 'action' => 'terminate', 'status' => 'queued', 'attempts' => 0,
                            'request' => ['reason' => 'Order refunded'], 'requested_by_type' => $staff->getMorphClass(), 'requested_by_id' => $staff->id,
                        ]);
                    }
                }
                if ($item->status !== 'active') {
                    $item->forceFill(['status' => 'cancelled'])->save();
                }
            }
        }
    }

    private function event(?string $orderId, string $type, string $message, array $data, bool $internal, StaffUser $staff): void
    {
        if ($orderId) {
            OrderStateMachine::event($orderId, $type, $message, $data, $internal, $staff);
        }
    }

    /** What can still be refunded on a payment (succeeded refunds and those approved or requested count). */
    public function refundable(Payment $p, ?string $except = null, bool $settledOnly = false): Money
    {
        $held = (string) Refund::query()->where('payment_id', $p->id)->when($except, fn ($q) => $q->whereKeyNot($except))
            ->whereIn('status', $settledOnly ? ['succeeded'] : ['requested', 'approved', 'processing', 'succeeded'])->sum('amount');

        return $p->amount->minus(MoneyMath::of($held === '' ? '0' : $held, $p->currency));
    }

    /** @param  list<string>  $states */
    private function lockOpen(Refund $refund, array $states): Refund
    {
        $r = Refund::query()->whereKey($refund->id)->lockForUpdate()->firstOrFail();
        if (! in_array($r->status, $states, true)) {
            throw ApiException::make('refund.state', 'This refund has already been decided.', 409);
        }

        return $r;
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Payments\Services;

use App\Core\Exceptions\ApiException;
use App\Core\Support\Money\MoneyMath;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Services\InvoiceSettlement;
use App\Modules\Billing\Services\LedgerPoster;
use App\Modules\Billing\Services\WalletService;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Identity\Models\User;
use App\Modules\Marketing\Services\ConversionTracker;
use App\Modules\Orders\Jobs\StartFulfilment;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Notifications\PaymentFailed;
use App\Modules\Orders\Notifications\PaymentReceived;
use App\Modules\Orders\Services\OrderStateMachine;
use App\Modules\Payments\Gateways\GatewayDriver;
use App\Modules\Payments\Models\GatewayWebhookEvent;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentGateway;
use App\Modules\Wallets\Models\Wallet;
use Brick\Money\Money;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Payment attempts for orders, and the single place a payment becomes "succeeded".
 *
 * confirm() is the funnel every verified result goes through — a provider query after the customer
 * returns, a signed provider notification, staff confirming a bank transfer, or an account-balance
 * debit. It locks the payment, is idempotent (a second confirmation changes nothing), checks the
 * amount and currency against the attempt, allocates to the invoice, posts the ledger and only then
 * moves the order to paid. Money that arrives for a cancelled or already-paid order is never lost:
 * it is credited to the customer's account balance and flagged for staff.
 */
final class PaymentService
{
    public function __construct(
        private readonly GatewayRegistry $gateways,
        private readonly LedgerPoster $ledger,
        private readonly OrderStateMachine $states,
    ) {}

    /**
     * Start (or resume) paying an order.
     *
     * @return array{payment: Payment, next: array<string, mixed>}
     */
    public function start(Order $order, string $gatewayCode, User $user, string $returnBase): array
    {
        $gateway = $this->gateways->available($order->currency)->firstWhere('code', $gatewayCode)
            ?? throw ApiException::make('payments.method_unavailable', 'That payment method is not available for '.$order->currency.'.', 422);
        $driver = $this->gateways->driver($gateway);

        $payment = DB::transaction(function () use ($order, $gateway, $user) {
            /** @var Order $locked */
            $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, ['pending', 'awaiting_payment'], true)) {
                throw ApiException::make('payments.not_payable', 'This order does not need a payment.', 409);
            }
            if ($locked->held_at) {
                throw ApiException::make('order.on_hold', 'This order is on hold. Please contact support.', 409);
            }
            if ($locked->payment_due_at && $locked->payment_due_at->isPast()) {
                throw ApiException::make('payments.order_expired', 'The time to pay for this order has passed. Place a new order.', 409);
            }
            $invoice = Invoice::query()->where('order_id', $locked->id)->where('status', '!=', 'void')->latest()->firstOrFail();
            $due = $invoice->total->minus($invoice->amount_paid);
            if (! $due->isPositive()) {
                throw ApiException::make('payments.nothing_due', 'Nothing is left to pay on this order.', 409);
            }

            $open = Payment::query()->where('order_id', $locked->id)->whereIn('status', ['initiated', 'pending'])->lockForUpdate()->first();
            if ($open) {
                // A reported bank transfer is waiting for staff: do not start a second payment over it.
                if ($open->customer_submitted_at) {
                    throw ApiException::make('payments.awaiting_verification', 'You have reported a bank transfer for this order. We are checking it; you will get an email when it is confirmed.', 409);
                }
                if ($open->payment_gateway_id === $gateway->id && $gateway->driver === 'bank_transfer') {
                    return $open; // same instructions and reference again
                }
                $open->forceFill(['status' => 'cancelled', 'failure_reason' => 'Replaced by a new payment attempt.'])->save();
            }
            $attempt = (int) Payment::query()->where('order_id', $locked->id)->max('attempt') + 1;
            $payment = Payment::query()->create([
                'organization_id' => $locked->organization_id, 'payment_gateway_id' => $gateway->id, 'status' => 'initiated',
                'currency' => $locked->currency, 'amount' => MoneyMath::toDecimalString($due), 'method' => $gateway->driver,
                'idempotency_key' => 'order:'.$locked->id.':attempt:'.$attempt, 'initiated_by' => $user->id,
                'order_id' => $locked->id, 'invoice_id' => $invoice->id, 'reference' => $this->reference(), 'attempt' => $attempt,
                'expires_at' => $locked->payment_due_at, 'livemode' => ! $gateway->test_mode,
            ]);
            $locked->forceFill(['payment_method' => $gateway->code])->save();
            if ($locked->status === 'pending') {
                $this->states->transition($locked, 'awaiting_payment', $user, 'Payment started');
            }
            OrderStateMachine::event($locked, 'payment.started', "Payment started with {$gateway->name} (attempt {$attempt}).", ['payment_id' => $payment->id, 'reference' => $payment->reference], actor: $user);

            if ($gateway->driver === 'wallet') {
                $this->debitWallet($payment, $locked->organization_id, 'Order '.$locked->number.' paid from account balance');
                $payment->refresh();
            }

            return $payment;
        });

        if ($payment->status === 'succeeded') {
            return ['payment' => $payment->refresh(), 'next' => ['type' => 'completed']];
        }
        $contact = (array) $order->contact;
        $next = $this->launch($payment, $gateway, $driver, $returnBase, [
            'name' => (string) ($contact['name'] ?? $user->name), 'email' => (string) ($contact['email'] ?? $user->email), 'phone' => $contact['phone'] ?? null, 'address' => (array) $order->billing_address,
        ], 'Nelsis Cloud order '.$order->number);

        return ['payment' => $payment->refresh(), 'next' => $next];
    }

    /**
     * Start (or resume) paying an issued invoice that is not tied to an order: renewals, usage,
     * one-time and deposit invoices. Same drivers and the same verification as order payments.
     *
     * @return array{payment: Payment, next: array<string, mixed>}
     */
    public function startForInvoice(Invoice $invoice, string $gatewayCode, User $user, string $returnBase): array
    {
        if ($invoice->order_id) {
            throw ApiException::make('payments.use_order', 'This invoice belongs to an order. Pay it from the order page.', 409);
        }
        $gateway = $this->gateways->available($invoice->currency)->firstWhere('code', $gatewayCode)
            ?? throw ApiException::make('payments.method_unavailable', 'That payment method is not available for '.$invoice->currency.'.', 422);
        if ($gateway->driver === 'wallet' && $invoice->kind === 'deposit') {
            throw ApiException::make('payments.method_unavailable', 'Add funds with a card, mobile banking or bank transfer.', 422);
        }
        $driver = $this->gateways->driver($gateway);

        $payment = DB::transaction(function () use ($invoice, $gateway, $user) {
            /** @var Invoice $inv */
            $inv = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if (! in_array($inv->status, ['unpaid', 'partially_paid', 'overdue'], true)) {
                throw ApiException::make('payments.not_payable', 'This invoice does not need a payment.', 409);
            }
            $due = $inv->total->minus($inv->amount_paid)->minus($inv->amount_credited);
            $open = Payment::query()->where('invoice_id', $inv->id)->whereNull('order_id')->whereIn('status', ['initiated', 'pending'])->lockForUpdate()->first();
            if ($open) {
                if ($open->customer_submitted_at) {
                    throw ApiException::make('payments.awaiting_verification', 'You have reported a bank transfer for this invoice. We are checking it and will email you when it is confirmed.', 409);
                }
                if ($open->payment_gateway_id === $gateway->id && $gateway->driver === 'bank_transfer') {
                    return $open;
                }
                $open->forceFill(['status' => 'cancelled', 'failure_reason' => 'Replaced by a new payment attempt.'])->save();
            }
            $attempt = (int) Payment::query()->where('invoice_id', $inv->id)->whereNull('order_id')->max('attempt') + 1;
            $payment = Payment::query()->create([
                'organization_id' => $inv->organization_id, 'payment_gateway_id' => $gateway->id, 'status' => 'initiated', 'currency' => $inv->currency,
                'amount' => MoneyMath::toDecimalString($due), 'method' => $gateway->driver, 'idempotency_key' => 'invoice:'.$inv->id.':attempt:'.$attempt,
                'initiated_by' => $user->id, 'invoice_id' => $inv->id, 'reference' => $this->reference(), 'attempt' => $attempt, 'livemode' => ! $gateway->test_mode,
            ]);
            if ($gateway->driver === 'wallet') {
                $this->debitWallet($payment, $inv->organization_id, 'Invoice '.$inv->number.' paid from account balance');
                $payment->refresh(); // confirm() settles a fresh copy; the driver must not start a second attempt
            }

            return $payment;
        });
        if ($payment->status === 'succeeded') {
            return ['payment' => $payment->refresh(), 'next' => ['type' => 'completed']];
        }
        $next = $this->launch($payment, $gateway, $driver, $returnBase, [
            'name' => $user->name, 'email' => $user->email, 'phone' => $user->phone, 'address' => (array) $invoice->billing_address,
        ], 'Nelsis Cloud invoice '.$invoice->number);

        return ['payment' => $payment->refresh(), 'next' => $next];
    }

    /**
     * Pay an invoice from the organisation's account balance without a customer present (renewal
     * auto-pay). Returns false when the balance is short or the invoice is not payable.
     */
    public function autoPayFromWallet(Invoice $invoice): bool
    {
        $gateway = PaymentGateway::query()->where(['driver' => 'wallet', 'enabled' => true])->first();
        if (! $gateway || $invoice->order_id || $invoice->kind === 'deposit') {
            return false;
        }

        return DB::transaction(function () use ($invoice, $gateway) {
            $inv = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $due = $inv->total->minus($inv->amount_paid)->minus($inv->amount_credited);
            if (! in_array($inv->status, ['unpaid', 'partially_paid', 'overdue'], true) || ! $due->isPositive()
                || Payment::query()->where('invoice_id', $inv->id)->whereIn('status', ['initiated', 'pending'])->exists()) {
                return false;
            }
            $wallet = Wallet::query()->where(['organization_id' => $inv->organization_id, 'currency' => $inv->currency, 'status' => 'active'])->first();
            if (! $wallet || $wallet->balance->isLessThan($due)) {
                return false;
            }
            $attempt = (int) Payment::query()->where('invoice_id', $inv->id)->whereNull('order_id')->max('attempt') + 1;
            $payment = Payment::query()->create([
                'organization_id' => $inv->organization_id, 'payment_gateway_id' => $gateway->id, 'status' => 'initiated', 'currency' => $inv->currency,
                'amount' => MoneyMath::toDecimalString($due), 'method' => 'wallet', 'idempotency_key' => 'invoice:'.$inv->id.':autopay',
                'invoice_id' => $inv->id, 'reference' => $this->reference(), 'attempt' => $attempt, 'livemode' => ! $gateway->test_mode,
            ]);
            $this->debitWallet($payment, $inv->organization_id, 'Invoice '.$inv->number.' paid automatically from account balance');

            return true;
        });
    }

    /**
     * The customer came back from the provider. Ask the provider (never the query string) what happened.
     *
     * @param  array<string, mixed>  $params
     */
    public function checkReturn(Payment $payment, array $params): Payment
    {
        $gateway = $payment->paymentGateway()->firstOrFail();
        if (in_array($payment->status, ['succeeded', 'refunded', 'partially_refunded'], true) || $gateway->driver === 'bank_transfer') {
            return $payment;
        }
        try {
            $this->apply($payment, $gateway, $this->gateways->driver($gateway)->verify($payment, $gateway, $params), 'gateway_api');
        } catch (Throwable $e) {
            // The provider could not be asked right now: the customer sees "confirming" and the scheduled check keeps trying.
            Log::warning('payment.check_failed', ['payment' => $payment->id, 'gateway' => $gateway->code, 'error' => $e->getMessage()]);
        }

        return $payment->refresh();
    }

    /**
     * Staff ask the provider about a payment now (works on any open or held payment, including ones flagged for review).
     * A provider that cannot be reached is reported to the caller instead of being swallowed.
     */
    public function recheck(Payment $payment): Payment
    {
        $gateway = $payment->paymentGateway()->firstOrFail();
        if ($this->gateways->provider($gateway) === null) {
            throw ApiException::make('payments.not_provider', 'Only payments made through an online provider can be checked with the provider.', 422);
        }
        try {
            $result = $this->gateways->driver($gateway)->verify($payment, $gateway, []);
        } catch (Throwable $e) {
            Log::warning('payment.recheck_failed', ['payment' => $payment->id, 'gateway' => $gateway->code, 'error' => $e->getMessage()]);

            throw ApiException::make('payments.provider_unavailable', 'The payment provider could not be reached. Try again in a moment.', 502);
        }
        $this->apply($payment, $gateway, $result, 'gateway_api');

        return $payment->refresh();
    }

    /**
     * Ask the provider about every open online payment that is older than the grace period (a lost return or
     * notification), and close the ones nobody finished. Run on a schedule.
     *
     * @return array{checked:int, resolved:int, abandoned:int, errors:int}
     */
    public function reconcilePending(int $limit = 200): array
    {
        $stats = ['checked' => 0, 'resolved' => 0, 'abandoned' => 0, 'errors' => 0];
        $payments = Payment::query()->whereIn('status', ['initiated', 'pending'])->where('needs_review', false)->whereNull('customer_submitted_at')
            ->where('created_at', '<', now()->subMinutes((int) config('nelsis.payments.reconcile_after_minutes', 20)))->where('created_at', '>', now()->subDays(14))
            ->orderByRaw('provider_checked_at asc nulls first')->limit($limit * 3)->get();
        foreach ($payments as $payment) {
            if ($stats['checked'] >= $limit) {
                break;
            }
            // Older payments are asked about less often, so a thousand abandoned checkouts do not become a thousand calls every ten minutes.
            if ($payment->created_at?->lt(now()->subHours(6)) && $payment->provider_checked_at?->gt(now()->subHour())) {
                continue;
            }
            $gateway = $payment->paymentGateway()->first();
            if (! $gateway || $this->gateways->provider($gateway) === null) {
                continue;
            }
            $stats['checked']++;
            try {
                $this->apply($payment, $gateway, $this->gateways->driver($gateway)->verify($payment, $gateway, []), 'gateway_api');
            } catch (Throwable $e) {
                $stats['errors']++;
                Log::warning('payment.reconcile_failed', ['payment' => $payment->id, 'gateway' => $gateway->code, 'error' => $e->getMessage()]);
                Payment::query()->whereKey($payment->id)->update(['provider_checked_at' => now(), 'reconcile_attempts' => DB::raw('reconcile_attempts + 1')]);

                continue;
            }
            $fresh = $payment->refresh();
            if (in_array($fresh->status, ['succeeded', 'failed', 'cancelled'], true)) {
                $stats['resolved']++;
            } elseif ($fresh->created_at?->lt(now()->subHours((int) config('nelsis.payments.abandon_after_hours', 36))) && ! $fresh->needs_review) {
                $this->fail($fresh, 'The payment was not completed in time.', status: 'cancelled');
                $stats['abandoned']++;
            }
        }

        return $stats;
    }

    /** Put a payment in front of staff without changing its status. */
    public function flagForReview(Payment $payment, string $why): void
    {
        DB::transaction(function () use ($payment, $why) {
            $p = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $p->forceFill(['needs_review' => true, 'review_reason' => Str::limit(trim(($p->review_reason ? $p->review_reason.' ' : '').$why), 480, '')])->save();
            $this->event($p, 'payment.review', 'Payment held for review: '.$why, ['payment_id' => $p->id], true);
        });
    }

    /** A provider notification. Stored once per provider event id; replays are acknowledged and ignored. */
    public function notification(string $gatewayCode, Request $request): array
    {
        $gateway = $this->gateways->byCode($gatewayCode) ?? throw ApiException::make('payments.unknown_gateway', 'Unknown payment gateway.', 404);
        $driver = $this->gateways->driver($gateway);
        $note = $driver->notification($request, $gateway);
        if ($note['event_id'] === '') {
            throw ApiException::make('payments.notification_invalid', 'The notification has no event id.', 400);
        }
        $eventId = Str::limit($note['event_id'], 190, '');

        $inserted = DB::table('gateway_webhook_events')->insertOrIgnore([
            'id' => strtolower((string) Str::ulid()), 'payment_gateway_id' => $gateway->id, 'event_id' => $eventId, 'event_type' => isset($note['event_type']) ? Str::limit((string) $note['event_type'], 100, '') : null,
            'livemode' => $note['livemode'] ?? null, 'signature_valid' => $note['signature_valid'], 'payload' => json_encode($this->redact($request->all())), 'received_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $event = GatewayWebhookEvent::query()->where(['payment_gateway_id' => $gateway->id, 'event_id' => $eventId])->firstOrFail();
        if (! $event->processed_at && $event->signature_valid !== $note['signature_valid']) {
            $event->forceFill(['signature_valid' => $note['signature_valid']])->save(); // a retry after a provider outage can now verify
        }
        if (! $note['signature_valid']) {
            Log::warning('payment.notification_rejected', ['gateway' => $gatewayCode, 'event' => $eventId]);

            throw ApiException::make('payments.signature_invalid', 'The notification signature is not valid.', 400);
        }
        if ($inserted === 0 && $event->processed_at) {
            return ['duplicate' => true, 'status' => 'ignored'];
        }
        if (! empty($note['ignore']) && empty($note['txn_id'])) {
            $event->forceFill(['processed_at' => now(), 'processing_error' => null])->save();

            return ['duplicate' => false, 'status' => 'ignored'];
        }

        $payment = null;
        if ($note['reference'] ?? null) {
            $payment = Payment::query()->where(['payment_gateway_id' => $gateway->id, 'reference' => $note['reference']])->first();
        }
        if (! $payment && ! empty($note['txn_id'])) {
            $payment = Payment::query()->where(['payment_gateway_id' => $gateway->id, 'gateway_txn_id' => $note['txn_id']])->first();
        }
        if (! $payment) {
            $event->forceFill(['processed_at' => now(), 'processing_error' => ! empty($note['ignore']) ? null : 'No payment with this reference.'])->save();

            return ['duplicate' => false, 'status' => ! empty($note['ignore']) ? 'ignored' : 'unknown_reference'];
        }
        $event->forceFill(['payment_id' => $payment->id])->save();
        if (! empty($note['flag'])) {
            $this->flagForReview($payment, (string) $note['flag']);
            $event->forceFill(['processed_at' => now(), 'processing_error' => null])->save();

            return ['duplicate' => false, 'status' => 'flagged'];
        }
        if (! empty($note['ignore'])) {
            $event->forceFill(['processed_at' => now(), 'processing_error' => null])->save();

            return ['duplicate' => false, 'status' => 'ignored'];
        }
        try {
            $this->apply($payment, $gateway, $driver->verify($payment, $gateway, $note['params']), 'webhook');
        } catch (Throwable $e) {
            $event->forceFill(['processing_error' => Str::limit($e->getMessage(), 480, '')])->save();

            throw $e; // not acknowledged: the provider sends it again
        }
        $event->forceFill(['processed_at' => now(), 'processing_error' => null])->save();

        return ['duplicate' => false, 'status' => $payment->refresh()->status];
    }

    /** The customer tells us they have sent a bank transfer. Staff still have to confirm it arrived. */
    public function reportBankTransfer(Payment $payment, string $reference, User $user): Payment
    {
        return DB::transaction(function () use ($payment, $reference, $user) {
            $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, ['initiated', 'pending'], true) || $locked->method !== 'bank_transfer') {
                throw ApiException::make('payments.not_open', 'This payment is no longer waiting for a transfer.', 409);
            }
            $locked->forceFill(['status' => 'pending', 'customer_reference' => Str::limit(trim($reference), 115, ''), 'customer_submitted_at' => now()])->save();
            $this->event($locked, 'payment.reported', 'Bank transfer reported with reference '.$locked->customer_reference.'. Waiting for our team to confirm it arrived.', ['payment_id' => $locked->id], actor: $user);

            return $locked;
        });
    }

    /** Staff confirm a bank transfer arrived (amount as received). */
    public function staffConfirm(Payment $payment, StaffUser $staff, int $receivedMinor, string $bankReference, ?string $note): Payment
    {
        if ($payment->method !== 'bank_transfer') {
            throw ApiException::make('payments.not_manual', 'Only bank transfers are confirmed by staff. Other methods are verified with the provider.', 422);
        }
        $this->confirm($payment, 'staff', $receivedMinor, $payment->currency, 'bank:'.Str::limit(trim($bankReference), 100, ''), ['bank_reference' => $bankReference, 'note' => $note], $staff);

        return $payment->refresh();
    }

    public function staffReject(Payment $payment, StaffUser $staff, string $reason): Payment
    {
        $this->fail($payment, $reason, $staff);

        return $payment->refresh();
    }

    /**
     * The verification funnel. Idempotent; safe under concurrent callers.
     *
     * @param  array<string, mixed>  $raw
     */
    public function confirm(Payment $payment, string $method, int $amountMinor, string $currency, ?string $txnId, array $raw = [], ?StaffUser $staff = null): void
    {
        $outcome = DB::transaction(function () use ($payment, $method, $amountMinor, $currency, $txnId, $raw, $staff) {
            /** @var Payment $p */
            $p = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if (in_array($p->status, ['succeeded', 'refunded', 'partially_refunded'], true)) {
                return null; // already confirmed: duplicate notification, double click, parallel return
            }
            if ($txnId && Payment::query()->where('payment_gateway_id', $p->payment_gateway_id)->where('gateway_txn_id', $txnId)->whereKeyNot($p->id)->exists()) {
                return $this->flag($p, 'The provider transaction '.$txnId.' is already recorded on another payment.');
            }
            if (strtoupper($currency) !== $p->currency || $amountMinor !== MoneyMath::toMinor($p->amount)) {
                return $this->flag($p, sprintf('Amount mismatch: expected %s %s, provider reported %s %s.', $p->currency, $p->amount->getAmount(), strtoupper($currency), MoneyMath::fromMinor($amountMinor, strtoupper($currency) ?: $p->currency)->getAmount()));
            }

            $p->forceFill([
                'status' => 'succeeded', 'verified_at' => now(), 'verification_method' => $method, 'verified_by' => $staff?->id,
                'gateway_txn_id' => $txnId, 'raw_payload' => $raw ?: null, 'failure_reason' => null, 'needs_review' => false,
            ])->save();
            if ($method !== 'wallet') {
                $this->ledger->post('payment.received', $p->currency, [
                    ['account' => $method === 'staff' ? '1010' : '1000', 'debit' => $p->amount],
                    ['account' => '1100', 'credit' => $p->amount],
                ], 'payment.received:'.$p->id, 'Payment '.$p->reference, $p, $p->organization_id);
            }

            /** @var Order|null $order */
            $order = $p->order_id ? Order::query()->whereKey($p->order_id)->lockForUpdate()->firstOrFail() : null;
            $invoice = Invoice::query()->whereKey($p->invoice_id)->lockForUpdate()->first();
            $open = $invoice && ! in_array($invoice->status, ['void', 'draft'], true) ? $invoice->total->minus($invoice->amount_paid)->minus($invoice->amount_credited) : MoneyMath::zero($p->currency);
            $accepting = $order ? in_array($order->status, ['pending', 'awaiting_payment'], true) : $open->isPositive();
            $apply = $accepting && $open->isPositive() ? ($p->amount->isGreaterThan($open) ? $open : $p->amount) : MoneyMath::zero($p->currency);

            if ($apply->isPositive() && $invoice) {
                $p->allocations()->create(['invoice_id' => $invoice->id, 'currency' => $p->currency, 'amount' => MoneyMath::toDecimalString($apply)]);
                $paid = $invoice->amount_paid->plus($apply);
                $settled = $paid->plus($invoice->amount_credited)->isGreaterThanOrEqualTo($invoice->total);
                $invoice->forceFill(['amount_paid' => MoneyMath::toDecimalString($paid), 'status' => $settled ? 'paid' : 'partially_paid',
                    'paid_at' => $settled ? now() : null])->save();
            }
            $excess = $p->amount->minus($apply);
            $label = match ($method) {
                'staff' => 'confirmed by our team', 'wallet' => 'paid from account balance', 'webhook' => 'confirmed by the payment provider', default => 'verified with the payment provider',
            };
            $this->event($p, 'payment.succeeded', 'Payment of '.$p->currency.' '.number_format((float) (string) $p->amount->getAmount(), MoneyMath::minorDigits($p->currency)).' '.$label.'.',
                ['payment_id' => $p->id, 'reference' => $p->reference, 'method' => $method], actor: $staff);

            if ($excess->isPositive()) {
                $this->creditWallet($p, $excess, $order?->status === 'cancelled'
                    ? 'Payment arrived after the order was cancelled; credited to the account balance.'
                    : 'More was paid than was due; the difference is credited to the account balance.');
            }
            $invoicePaid = $invoice && $invoice->status === 'paid' && $apply->isPositive();
            if ($invoicePaid && $invoice->kind === 'deposit') {
                app(WalletService::class)->creditDeposit($invoice, $p);
            }
            if ($order && $invoicePaid && in_array($order->status, ['pending', 'awaiting_payment'], true)) {
                $this->states->transition($order, 'paid', $staff, 'Payment verified', manual: $staff !== null);
                app(ConversionTracker::class)->orderPaid($order->refresh());

                return ['order' => $order->id, 'invoice' => $invoice->id, 'paid' => true];
            }

            return ['order' => $order?->id, 'invoice' => $invoice?->id, 'paid' => false, 'invoice_paid' => $invoicePaid && ! $order];
        });

        $settled = $payment->refresh();
        if ($settled->status === 'succeeded' && ! $settled->livemode && in_array($method, ['gateway_api', 'webhook'], true)) {
            // A sandbox payment confirmed by the provider itself is the integration test that unlocks live mode.
            PaymentGateway::query()->whereKey($payment->payment_gateway_id)->whereNull('integration_verified_at')->update(['integration_verified_at' => now()]);
        }
        if (is_array($outcome) && $outcome['paid'] && $outcome['order']) {
            $order = Order::query()->findOrFail($outcome['order']);
            DB::afterCommit(function () use ($order) {
                StartFulfilment::dispatch($order->id);
                $order->placedBy()->first()?->notify(new PaymentReceived($order));
            });
        }
        if (is_array($outcome) && ($outcome['invoice_paid'] ?? false) && $outcome['invoice']) {
            $invoiceId = (string) $outcome['invoice'];
            DB::afterCommit(fn () => app(InvoiceSettlement::class)->paid($invoiceId));
        }
    }

    /** A failed, declined or abandoned attempt. The order stays open so the customer can try again. */
    public function fail(Payment $payment, string $reason, ?StaffUser $staff = null, string $status = 'failed'): void
    {
        $changed = DB::transaction(function () use ($payment, $reason, $staff, $status) {
            $p = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if (! in_array($p->status, ['initiated', 'pending'], true)) {
                return false;
            }
            $p->forceFill(['status' => $status, 'failure_reason' => $reason])->save();
            $this->event($p, $status === 'cancelled' ? 'payment.cancelled' : 'payment.failed',
                ($status === 'cancelled' ? 'Payment cancelled: ' : 'Payment failed: ').$reason, ['payment_id' => $p->id], actor: $staff);

            return true;
        });
        if ($changed && $status === 'failed') {
            if ($payment->order_id) {
                $order = Order::query()->find($payment->order_id);
                DB::afterCommit(fn () => $order?->placedBy()->first()?->notify(new PaymentFailed($order, $reason)));
            }
        }
    }

    /** @param  array<string, mixed>  $result */
    private function apply(Payment $payment, PaymentGateway $gateway, array $result, string $method): void
    {
        Payment::query()->whereKey($payment->id)->update(['provider_status' => $result['status'], 'provider_checked_at' => now(), 'reconcile_attempts' => DB::raw('reconcile_attempts + 1')]);
        if (! empty($result['review']) && $result['status'] === 'pending') {
            DB::transaction(fn () => $this->flag(Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail(), (string) $result['review']));

            return;
        }
        match ($result['status']) {
            'succeeded' => $this->confirm($payment, $method, (int) ($result['amount_minor'] ?? 0), (string) ($result['currency'] ?? ''), $result['txn_id'] ?? null, (array) ($result['raw'] ?? [])),
            'failed' => $this->fail($payment, (string) ($result['reason'] ?? 'The payment was declined.')),
            'cancelled' => $this->fail($payment, (string) ($result['reason'] ?? 'The payment was cancelled.'), status: 'cancelled'),
            default => null,
        };
    }

    /**
     * Ask the driver to open the payment at the provider. Everything the driver needs comes from here, and
     * everything it returns that is private to us (session ids) stays on the payment, not in the response.
     *
     * @param  array{name:string, email:string, phone:?string, address:array<string, mixed>}  $customer
     * @return array<string, mixed>
     */
    private function launch(Payment $payment, PaymentGateway $gateway, GatewayDriver $driver, string $returnBase, array $customer, string $description): array
    {
        $callback = fn (string $outcome) => url('/api/v1/payments/return/'.$gateway->code.'/'.$payment->id.'/'.$outcome);
        try {
            $next = $driver->start($payment, $gateway, [
                'return_url' => $returnBase.'?payment='.$payment->id, 'cancel_url' => $returnBase.'?payment='.$payment->id.'&cancelled=1',
                'notify_url' => url('/api/v1/payments/notifications/'.$gateway->code),
                'callbacks' => ['success' => $callback('success'), 'fail' => $callback('fail'), 'cancel' => $callback('cancel')],
                'customer' => $customer, 'description' => $description,
            ]);
        } catch (Throwable $e) {
            Log::warning('payment.start_failed', ['payment' => $payment->id, 'gateway' => $gateway->code, 'error' => $e->getMessage()]);
            $this->fail($payment, 'The payment provider could not be reached. Please try again or choose another method.');

            throw ApiException::make('payments.provider_unavailable', 'The payment provider could not be reached. Please try again in a moment or choose another payment method.', 502);
        }
        $data = array_merge((array) ($next['provider_data'] ?? []), ['return_base' => $returnBase]);
        unset($next['provider_data']);
        $payment->forceFill(['provider_data' => array_merge((array) $payment->provider_data, $data)])->save();
        if ($payment->status === 'initiated') {
            $payment->forceFill(['status' => 'pending'])->save();
        }

        return $next;
    }

    private function debitWallet(Payment $payment, string $organizationId, string $description): void
    {
        $wallet = Wallet::query()->where(['organization_id' => $organizationId, 'currency' => $payment->currency, 'status' => 'active'])->lockForUpdate()->first();
        if (! $wallet || $wallet->balance->isLessThan($payment->amount)) {
            throw ApiException::make('payments.insufficient_balance', 'Your account balance is not enough to pay this order.', 422);
        }
        $this->ledger->post('wallet.spend', $payment->currency, [
            ['account' => '2000', 'debit' => $payment->amount, 'wallet_id' => $wallet->id],
            ['account' => '1100', 'credit' => $payment->amount],
        ], 'wallet.spend:'.$payment->id, $description, $payment, $organizationId);
        $wallet->forceFill(['balance' => MoneyMath::toDecimalString($wallet->balance->minus($payment->amount))])->save();
        $this->confirm($payment, 'wallet', MoneyMath::toMinor($payment->amount), $payment->currency, 'wallet:'.$payment->id);
    }

    private function creditWallet(Payment $p, Money $amount, string $why): void
    {
        $wallet = Wallet::query()->where(['organization_id' => $p->organization_id, 'currency' => $p->currency])->lockForUpdate()->first()
            ?? Wallet::query()->create(['organization_id' => $p->organization_id, 'currency' => $p->currency, 'balance' => '0', 'status' => 'active']);
        $this->ledger->post('wallet.credit', $p->currency, [
            ['account' => '1100', 'debit' => $amount],
            ['account' => '2000', 'credit' => $amount, 'wallet_id' => $wallet->id],
        ], 'wallet.credit:'.$p->id, $why, $p, $p->organization_id);
        $wallet->forceFill(['balance' => MoneyMath::toDecimalString($wallet->balance->plus($amount))])->save();
        $p->forceFill(['needs_review' => true, 'review_reason' => $why])->save();
        $this->event($p, 'payment.credited', $why, ['payment_id' => $p->id, 'amount' => (string) $amount->getAmount()]);
    }

    private function flag(Payment $p, string $why): array
    {
        $otherOpen = Payment::query()->where($p->order_id ? 'order_id' : 'invoice_id', $p->order_id ?? $p->invoice_id)->whereKeyNot($p->id)->whereIn('status', ['initiated', 'pending'])->exists();
        $p->forceFill(['status' => $otherOpen ? $p->status : 'pending', 'needs_review' => true, 'review_reason' => $why])->save();
        $this->event($p, 'payment.review', 'Payment held for review: '.$why, ['payment_id' => $p->id], true);
        $this->event($p, 'payment.checking', 'We are checking your payment. You will get an email as soon as it is confirmed.', ['payment_id' => $p->id]);

        return ['order' => $p->order_id, 'invoice' => $p->invoice_id, 'paid' => false];
    }

    /** Order timeline entry when the payment belongs to an order. */
    private function event(Payment $p, string $type, string $message, array $data = [], bool $internal = false, ?Authenticatable $actor = null): void
    {
        if ($p->order_id) {
            OrderStateMachine::event((string) $p->order_id, $type, $message, $data, $internal, $actor);
        }
    }

    private function reference(): string
    {
        do {
            $ref = 'NCL'.strtoupper(Str::random(9));
        } while (Payment::query()->where('reference', $ref)->exists());

        return $ref;
    }

    /** @param  array<string, mixed>  $payload  @return array<string, mixed> */
    private function redact(array $payload): array
    {
        foreach (['store_passwd', 'card_no', 'card_number', 'cvv', 'password', 'signature_key', 'cardnumber'] as $k) {
            unset($payload[$k]);
        }

        return $payload;
    }
}

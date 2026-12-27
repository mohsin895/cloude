<?php

declare(strict_types=1);

namespace App\Modules\Payments\Gateways;

use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentGateway;
use App\Modules\Payments\Models\Refund;

/**
 * Providers whose API can send money back to the customer. Without this interface a refund to the original
 * method is sent by staff in the provider's dashboard and recorded here.
 */
interface RefundsViaProvider
{
    /**
     * Send the refund. Called only for an approved refund, from a queued job.
     *
     * @return array{status:'succeeded'|'processing'|'failed', ref:?string, reason?:string, raw?:array<string, mixed>}
     */
    public function refund(Payment $payment, PaymentGateway $gateway, Refund $refund): array;

    /**
     * Ask about a refund that is still processing.
     *
     * @return array{status:'succeeded'|'processing'|'failed', ref:?string, reason?:string, raw?:array<string, mixed>}
     */
    public function refundStatus(Payment $payment, PaymentGateway $gateway, Refund $refund): array;

    /** True when sending the same request again (same idempotency key) can never refund twice. */
    public function refundIsIdempotent(): bool;
}

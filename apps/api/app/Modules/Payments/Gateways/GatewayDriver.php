<?php

declare(strict_types=1);

namespace App\Modules\Payments\Gateways;

use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentGateway;
use Illuminate\Http\Request;

/**
 * A payment method. Drivers never mark anything paid themselves: they start a payment and report what
 * the provider says. PaymentService decides, and only on the provider's own word (a server-to-server
 * query or a signed notification) — never on a browser redirect or query string.
 */
interface GatewayDriver
{
    /** Whether the gateway is configured well enough to take payments. */
    public function ready(PaymentGateway $gateway): bool;

    /**
     * `callbacks` are our own endpoints for providers that send the customer back with a POST (a Next.js page
     * cannot receive one): they answer with a redirect to `return_url`/`cancel_url` and trust nothing in the request.
     * `provider_data` in the result is stored on the payment (session and order ids the later checks need).
     *
     * @param  array{return_url:string, cancel_url:string, notify_url:string, callbacks:array{success:string, fail:string, cancel:string}, customer:array{name:string, email:string, phone?:?string, address?:array<string, mixed>}, description:string}  $ctx
     * @return array{type:'redirect', url:string, provider_data?:array<string, mixed>}|array{type:'instructions', instructions:string, reference:string}|array{type:'completed'}
     */
    public function start(Payment $payment, PaymentGateway $gateway, array $ctx): array;

    /**
     * Ask the provider about this payment.
     *
     * @param  array<string, mixed>  $params  identifiers from a return or notification (never trusted for status)
     * @return array{status:'succeeded'|'failed'|'cancelled'|'pending', txn_id?:?string, amount_minor?:?int, currency?:?string, reason?:?string, review?:?string, raw?:array<string, mixed>}
     */
    public function verify(Payment $payment, PaymentGateway $gateway, array $params): array;

    /**
     * Read a provider notification. A notification is never taken at its word: the payment service always asks the
     * provider (verify) before changing anything. `ignore` marks events we receive but have nothing to do with;
     * `flag` asks for staff review (a dispute, a refund made outside this system); `txn_id` finds the payment when
     * the event carries no reference of ours.
     *
     * @return array{event_id:string, signature_valid:bool, reference:?string, params:array<string, mixed>, event_type?:?string, ignore?:bool, flag?:?string, txn_id?:?string, livemode?:?bool}
     */
    public function notification(Request $request, PaymentGateway $gateway): array;
}

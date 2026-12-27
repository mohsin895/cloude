<?php

declare(strict_types=1);

namespace App\Modules\Payments\Gateways;

use App\Core\Exceptions\ApiException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentGateway;
use Illuminate\Http\Request;

/**
 * Bank transfer: the customer is shown the bank details staff entered and a payment reference. The
 * payment stays pending until a member of staff with payments.verify confirms the money arrived.
 */
final class BankTransferGateway implements GatewayDriver
{
    public function ready(PaymentGateway $gateway): bool
    {
        return trim((string) $gateway->instructions) !== '';
    }

    /** @return array{type:'instructions', instructions:string, reference:string} */
    public function start(Payment $payment, PaymentGateway $gateway, array $ctx): array
    {
        return ['type' => 'instructions', 'instructions' => (string) $gateway->instructions, 'reference' => (string) $payment->reference];
    }

    public function verify(Payment $payment, PaymentGateway $gateway, array $params): array
    {
        return ['status' => 'pending'];
    }

    public function notification(Request $request, PaymentGateway $gateway): array
    {
        throw ApiException::make('payments.no_notifications', 'Bank transfers are confirmed by staff.', 404);
    }
}

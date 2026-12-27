<?php

declare(strict_types=1);

namespace App\Modules\Payments\Gateways;

use App\Core\Exceptions\ApiException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentGateway;
use Illuminate\Http\Request;

/** Account balance. The debit itself is posted by PaymentService inside the payment's transaction. */
final class WalletGateway implements GatewayDriver
{
    public function ready(PaymentGateway $gateway): bool
    {
        return true;
    }

    /** @return array{type:'completed'} */
    public function start(Payment $payment, PaymentGateway $gateway, array $ctx): array
    {
        return ['type' => 'completed'];
    }

    public function verify(Payment $payment, PaymentGateway $gateway, array $params): array
    {
        return ['status' => $payment->status === 'succeeded' ? 'succeeded' : 'failed'];
    }

    public function notification(Request $request, PaymentGateway $gateway): array
    {
        throw ApiException::make('payments.no_notifications', 'Account balance payments have no notifications.', 404);
    }
}

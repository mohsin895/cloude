<?php

declare(strict_types=1);

namespace App\Modules\Payments\Gateways\Concerns;

use App\Core\Support\Money\MoneyMath;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentGateway;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Throwable;

/** Small helpers shared by the provider adapters. */
trait CallsProvider
{
    protected function http(int $timeout = 20): PendingRequest
    {
        return Http::timeout($timeout)->connectTimeout(8)->acceptJson();
    }

    protected function cred(PaymentGateway $gateway, string $key): string
    {
        return trim((string) ($gateway->credentials()[$key] ?? ''));
    }

    /** True when every named credential of the active mode is present. @param list<string> $keys */
    protected function hasCreds(PaymentGateway $gateway, array $keys): bool
    {
        foreach ($keys as $key) {
            if ($this->cred($gateway, $key) === '') {
                return false;
            }
        }

        return true;
    }

    /** The attempt's amount as the provider wants it: a decimal string at the currency's own scale. */
    protected function decimal(Payment $payment): string
    {
        return MoneyMath::toProviderDecimal($payment->amount);
    }

    /** A provider's amount text and currency as minor units, or null when it cannot be read as money. */
    protected function minor(?string $amount, string $currency): ?int
    {
        if ($amount === null || $amount === '' || ! preg_match('/^[A-Z]{3}$/', $currency)) {
            return null;
        }
        try {
            return MoneyMath::toMinor(MoneyMath::rounded(MoneyMath::of($amount, $currency)));
        } catch (Throwable) {
            return null;
        }
    }

    protected function deciToMinor(Payment $payment, string $decimalAmount): ?int
    {
        return $this->minor($decimalAmount, $payment->currency);
    }
}

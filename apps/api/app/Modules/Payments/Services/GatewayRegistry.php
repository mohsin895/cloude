<?php

declare(strict_types=1);

namespace App\Modules\Payments\Services;

use App\Modules\Payments\Gateways\AamarPayGateway;
use App\Modules\Payments\Gateways\BankTransferGateway;
use App\Modules\Payments\Gateways\GatewayDriver;
use App\Modules\Payments\Gateways\PayPalGateway;
use App\Modules\Payments\Gateways\ProviderGateway;
use App\Modules\Payments\Gateways\SandboxGateway;
use App\Modules\Payments\Gateways\ShurjoPayGateway;
use App\Modules\Payments\Gateways\SslCommerzGateway;
use App\Modules\Payments\Gateways\StripeGateway;
use App\Modules\Payments\Gateways\WalletGateway;
use App\Modules\Payments\Models\PaymentGateway;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Maps payment_gateways.driver to a driver and lists what a customer can pay with. Adding a provider means
 * registering its class here (or under config('nelsis.payments.drivers')); the billing engine is untouched.
 */
final class GatewayRegistry
{
    public const DRIVERS = [
        'bank_transfer' => BankTransferGateway::class,
        'wallet' => WalletGateway::class,
        'sslcommerz' => SslCommerzGateway::class,
        'aamarpay' => AamarPayGateway::class,
        'shurjopay' => ShurjoPayGateway::class,
        'stripe' => StripeGateway::class,
        'paypal' => PayPalGateway::class,
        'sandbox' => SandboxGateway::class,
    ];

    /** @return array<string, class-string<GatewayDriver>> */
    public static function drivers(): array
    {
        return array_merge(self::DRIVERS, (array) config('nelsis.payments.drivers', []));
    }

    public function driver(PaymentGateway $gateway): GatewayDriver
    {
        $class = self::drivers()[$gateway->driver] ?? throw new InvalidArgumentException("No payment driver “{$gateway->driver}”.");

        return app($class);
    }

    /** Online providers (those with credentials, health and a hard currency list) as opposed to bank transfer, balance and the dev sandbox. */
    public function provider(PaymentGateway $gateway): ?ProviderGateway
    {
        $driver = $this->driver($gateway);

        return $driver instanceof ProviderGateway ? $driver : null;
    }

    /** Currencies the gateway may be set to: what the provider can settle, never more. @return list<string>|null null = no provider limit */
    public function providerCurrencies(PaymentGateway $gateway): ?array
    {
        $list = $this->provider($gateway)?->supportedCurrencies();
        if ($list === null || in_array('*', $list, true)) {
            return null;
        }

        return array_map('strtoupper', $list);
    }

    public function accepts(PaymentGateway $gateway, string $currency): bool
    {
        $currency = strtoupper($currency);
        $limit = $this->providerCurrencies($gateway);

        return in_array($currency, array_map('strtoupper', (array) $gateway->currencies), true) && ($limit === null || in_array($currency, $limit, true));
    }

    /** Enabled, configured, healthy gateways that accept the currency. @return Collection<int, PaymentGateway> */
    public function available(string $currency): Collection
    {
        return PaymentGateway::query()->where('enabled', true)->whereIn('driver', array_keys(self::drivers()))->orderBy('sort')->get()
            ->filter(fn (PaymentGateway $g) => $this->accepts($g, $currency) && $g->health_status !== 'down' && $this->modeAllowed($g) && $this->driver($g)->ready($g))
            ->values();
    }

    /** A provider in live mode only takes payments where live payments are allowed (production); sandbox mode works anywhere. */
    private function modeAllowed(PaymentGateway $g): bool
    {
        return $g->test_mode || $this->provider($g) === null || app()->environment((array) config('nelsis.payments.live_environments', ['production']));
    }

    public function byCode(string $code): ?PaymentGateway
    {
        return PaymentGateway::query()->where('code', $code)->first();
    }
}

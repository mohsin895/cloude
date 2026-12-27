<?php

declare(strict_types=1);

namespace App\Modules\Payments\Gateways;

use App\Modules\Payments\Models\PaymentGateway;

/**
 * What every online payment provider adds to the base driver contract. Billing never sees any of this:
 * it only knows GatewayDriver. A new provider is one class that implements this interface plus one line in
 * config('nelsis.payments.drivers') (or GatewayRegistry::DRIVERS) — no change to the billing engine.
 */
interface ProviderGateway extends GatewayDriver
{
    /**
     * Currencies the provider can settle for us. A hard limit: the admin console can narrow it but never widen it.
     * `['*']` means "whatever the account is enabled for"; the admin's selection then decides.
     *
     * @return list<string>
     */
    public function supportedCurrencies(): array;

    /**
     * A cheap, read-only call that proves the credentials work and the provider answers. Never moves money.
     *
     * @return array{ok:bool, detail:string}
     */
    public function health(PaymentGateway $gateway): array;

    /**
     * The credentials the admin console collects for each mode. All are write-only.
     *
     * @return array<string, array{label:string, required:bool}>
     */
    public static function credentialFields(): array;

    /** Whether this driver's notifications carry a signature we verify (false: they are only a nudge to query the provider). */
    public function signsNotifications(): bool;
}

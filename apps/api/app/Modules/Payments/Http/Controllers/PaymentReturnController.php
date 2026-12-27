<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers;

use App\Modules\Payments\Models\Payment;
use Illuminate\Http\RedirectResponse;

/**
 * Some providers (SSLCommerz, aamarPay) send the customer back with a POST, which a web page cannot receive.
 * They are given this address instead. It reads nothing from the request — not the method, not the body, not the
 * query — and answers with a 303 to the return address we stored when the payment was started, where the web app
 * asks the API to check the payment with the provider. So it can neither mark anything paid nor be pointed anywhere else.
 */
final class PaymentReturnController
{
    public function __invoke(string $gateway, string $payment, string $outcome): RedirectResponse
    {
        $p = Payment::query()->whereKey($payment)->whereHas('paymentGateway', fn ($q) => $q->where('code', $gateway))->first();
        $base = $p ? (string) (($p->provider_data ?? [])['return_base'] ?? '') : '';
        $portal = rtrim((string) config('nelsis.portal_url'), '/');
        if (! $p || $base === '' || ! str_starts_with($base, $portal.'/')) {
            return redirect()->away($portal.'/account/billing', 303);
        }

        return redirect()->away($base.'?payment='.$p->id.($outcome === 'cancel' ? '&cancelled=1' : ''), 303);
    }
}

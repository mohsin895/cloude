<?php

declare(strict_types=1);

namespace App\Modules\Payments\Gateways;

use App\Core\Support\Money\MoneyMath;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentGateway;
use App\Modules\Payments\Models\SandboxPaymentSession;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Development sandbox. It behaves like a hosted payment page provider — its own session records, a
 * page where the tester approves or declines, signed notifications — so the whole verification path
 * can be exercised without a real account. No money moves. It only runs where
 * nelsis.payments.sandbox is on, and the application refuses to boot with it on in production.
 */
final class SandboxGateway implements GatewayDriver
{
    public static function enabled(): bool
    {
        return (bool) config('nelsis.payments.sandbox') && app()->environment(['local', 'testing']);
    }

    public static function secret(): string
    {
        return hash_hmac('sha256', 'nelsis-payment-sandbox', (string) config('app.key'));
    }

    public static function sign(string $body): string
    {
        return hash_hmac('sha256', $body, self::secret());
    }

    public function ready(PaymentGateway $gateway): bool
    {
        return self::enabled();
    }

    /** @return array{type:'redirect', url:string} */
    public function start(Payment $payment, PaymentGateway $gateway, array $ctx): array
    {
        $session = SandboxPaymentSession::query()->create([
            'token' => Str::random(40), 'payment_id' => $payment->id, 'currency' => $payment->currency,
            'amount' => MoneyMath::toDecimalString($payment->amount), 'status' => 'open', 'return_url' => $ctx['return_url'],
        ]);

        return ['type' => 'redirect', 'url' => rtrim((string) config('nelsis.portal_url'), '/').'/payments/sandbox/'.$session->token];
    }

    public function verify(Payment $payment, PaymentGateway $gateway, array $params): array
    {
        $session = SandboxPaymentSession::query()->where('payment_id', $payment->id)->latest()->first();
        if (! $session) {
            return ['status' => 'pending'];
        }

        return match ($session->status) {
            'approved' => ['status' => 'succeeded', 'txn_id' => $session->txn_id, 'amount_minor' => MoneyMath::toMinor($session->amount), 'currency' => $session->currency,
                'raw' => ['sandbox' => true, 'token' => $session->token, 'status' => 'approved']],
            'declined' => ['status' => 'failed', 'reason' => 'The test card was declined.', 'raw' => ['sandbox' => true, 'status' => 'declined']],
            'cancelled' => ['status' => 'cancelled', 'reason' => 'You left the payment page without paying.', 'raw' => ['sandbox' => true, 'status' => 'cancelled']],
            default => ['status' => 'pending'],
        };
    }

    public function notification(Request $request, PaymentGateway $gateway): array
    {
        $body = $request->getContent();
        $data = json_decode($body, true) ?: [];
        $valid = hash_equals(self::sign($body), (string) $request->header('X-Sandbox-Signature'))
            && abs(time() - (int) ($data['timestamp'] ?? 0)) <= (int) config('nelsis.payments.webhook_tolerance_seconds', 300);

        return ['event_id' => (string) ($data['event_id'] ?? ''), 'signature_valid' => $valid, 'reference' => $data['reference'] ?? null, 'params' => $data];
    }
}

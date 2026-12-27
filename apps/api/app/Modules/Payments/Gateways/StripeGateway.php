<?php

declare(strict_types=1);

namespace App\Modules\Payments\Gateways;

use App\Core\Support\Money\MoneyMath;
use App\Modules\Payments\Gateways\Concerns\CallsProvider;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentGateway;
use App\Modules\Payments\Models\Refund;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Stripe Checkout (hosted page), for merchants whose Stripe account country allows it. A Checkout Session is
 * created per attempt (idempotent on the attempt's key); the result is always read back from Stripe with the
 * Session API, and webhooks (checkout.session.*) are verified with the endpoint's signing secret over the raw
 * body (HMAC-SHA256 of "timestamp.body", 5 minute tolerance, any one v1 signature may match). Card data never
 * touches this system: the customer pays on stripe.com.
 *
 * Refunds use the Refunds API with an idempotency key, so a retry can never refund twice.
 * Status: written against Stripe's published API reference and tested against recorded responses only.
 */
final class StripeGateway implements ProviderGateway, RefundsViaProvider
{
    use CallsProvider;

    private const API = 'https://api.stripe.com';

    public static function credentialFields(): array
    {
        return [
            'secret_key' => ['label' => 'Secret key (sk_test_… or sk_live_…, or a restricted key)', 'required' => true],
            'webhook_secret' => ['label' => 'Webhook signing secret (whsec_…)', 'required' => false],
        ];
    }

    public function supportedCurrencies(): array
    {
        return ['*'];
    }

    public function signsNotifications(): bool
    {
        return true;
    }

    public function ready(PaymentGateway $gateway): bool
    {
        $key = $this->cred($gateway, 'secret_key');
        if ($key === '') {
            return false;
        }

        // A live key in sandbox mode (or the reverse) is refused outright: the mode flag must mean what it says.
        return $this->keyMatchesMode($key, $gateway->test_mode);
    }

    /** @return array{type:'redirect', url:string, provider_data:array<string, mixed>} */
    public function start(Payment $payment, PaymentGateway $gateway, array $ctx): array
    {
        $response = $this->http()->withToken($this->cred($gateway, 'secret_key'))->withHeaders(['Idempotency-Key' => 'session:'.$payment->idempotency_key])->asForm()->post(self::API.'/v1/checkout/sessions', [
            'mode' => 'payment', 'client_reference_id' => $payment->reference, 'customer_email' => $ctx['customer']['email'],
            'success_url' => $ctx['return_url'], 'cancel_url' => $ctx['cancel_url'],
            'line_items' => [[
                'quantity' => 1,
                'price_data' => ['currency' => strtolower($payment->currency), 'unit_amount' => MoneyMath::toMinor($payment->amount), 'product_data' => ['name' => Str::limit($ctx['description'], 200, '')]],
            ]],
            'metadata' => ['payment_id' => $payment->id, 'reference' => $payment->reference],
            'payment_intent_data' => ['metadata' => ['payment_id' => $payment->id, 'reference' => $payment->reference]],
        ]);
        $json = $response->json();
        if (! $response->successful() || ! is_array($json) || empty($json['url']) || empty($json['id'])) {
            throw new RuntimeException('Stripe did not open a checkout session: '.Str::limit((string) (is_array($json) ? ($json['error']['message'] ?? 'HTTP '.$response->status()) : 'HTTP '.$response->status()), 160, ''));
        }

        return ['type' => 'redirect', 'url' => (string) $json['url'], 'provider_data' => ['stripe_session_id' => (string) $json['id']]];
    }

    public function verify(Payment $payment, PaymentGateway $gateway, array $params): array
    {
        $id = (string) (($payment->provider_data ?? [])['stripe_session_id'] ?? '');
        if ($id === '') {
            return ['status' => 'pending'];
        }
        $response = $this->http()->withToken($this->cred($gateway, 'secret_key'))->get(self::API.'/v1/checkout/sessions/'.rawurlencode($id), ['expand' => ['payment_intent']]);
        $s = $response->json();
        if (! $response->successful() || ! is_array($s)) {
            throw new RuntimeException('Stripe could not be asked about the session (HTTP '.$response->status().').');
        }
        $pi = is_array($s['payment_intent'] ?? null) ? $s['payment_intent'] : [];
        $raw = ['session_id' => $s['id'] ?? null, 'status' => $s['status'] ?? null, 'payment_status' => $s['payment_status'] ?? null, 'payment_intent' => $pi['id'] ?? ($s['payment_intent'] ?? null),
            'amount_total' => $s['amount_total'] ?? null, 'currency' => $s['currency'] ?? null, 'livemode' => $s['livemode'] ?? null];

        if (($s['livemode'] ?? null) !== null && (bool) $s['livemode'] === $gateway->test_mode) {
            return ['status' => 'pending', 'review' => 'Stripe reported a '.($s['livemode'] ? 'live' : 'test').' payment on a gateway in '.$gateway->mode().' mode.', 'raw' => $raw];
        }
        if (($s['client_reference_id'] ?? null) !== $payment->reference) {
            return ['status' => 'pending', 'review' => 'The provider returned a different transaction reference.', 'raw' => $raw];
        }
        if (($s['status'] ?? '') === 'complete' && ($s['payment_status'] ?? '') === 'paid') {
            $txn = (string) ($pi['id'] ?? (is_string($s['payment_intent'] ?? null) ? $s['payment_intent'] : ''));

            return ['status' => 'succeeded', 'txn_id' => $txn !== '' ? $txn : null, 'currency' => strtoupper((string) ($s['currency'] ?? '')), 'amount_minor' => (int) ($s['amount_total'] ?? -1), 'raw' => $raw];
        }
        if (($s['status'] ?? '') === 'expired') {
            return ['status' => 'cancelled', 'reason' => 'The checkout session expired before it was paid.', 'raw' => $raw];
        }
        if (($s['status'] ?? '') === 'complete' && ($pi['status'] ?? '') === 'requires_payment_method') {
            return ['status' => 'failed', 'reason' => Str::limit((string) ($pi['last_payment_error']['message'] ?? 'The payment was declined.'), 200, ''), 'raw' => $raw];
        }

        return ['status' => 'pending', 'raw' => $raw]; // open, or complete with a delayed payment method still settling
    }

    public function notification(Request $request, PaymentGateway $gateway): array
    {
        $body = $request->getContent();
        $event = json_decode($body, true);
        $event = is_array($event) ? $event : [];
        $valid = $this->signatureValid($body, (string) $request->header('Stripe-Signature'), $this->cred($gateway, 'webhook_secret'));
        $live = isset($event['livemode']) ? (bool) $event['livemode'] : null;
        if ($live !== null && $live === $gateway->test_mode) {
            $valid = false; // an event from the other mode is never accepted by this gateway
        }
        $type = (string) ($event['type'] ?? '');
        $object = (array) ($event['data']['object'] ?? []);
        $base = ['event_id' => (string) ($event['id'] ?? ''), 'signature_valid' => $valid, 'event_type' => $type, 'livemode' => $live, 'params' => [], 'reference' => null];

        if (in_array($type, ['checkout.session.completed', 'checkout.session.async_payment_succeeded', 'checkout.session.async_payment_failed', 'checkout.session.expired'], true)) {
            return ['reference' => ($object['client_reference_id'] ?? null) ?: null] + $base;
        }
        if (str_starts_with($type, 'charge.dispute.')) {
            return ['txn_id' => (string) ($object['payment_intent'] ?? ''), 'flag' => 'A dispute was opened on this payment at Stripe ('.Str::limit((string) ($object['reason'] ?? 'no reason given'), 60, '').').'] + $base;
        }
        if ($type === 'charge.refunded' || str_starts_with($type, 'refund.')) {
            return ['txn_id' => (string) ($object['payment_intent'] ?? ''), 'ignore' => true] + $base; // our own refunds report back by polling
        }

        return ['ignore' => true] + $base;
    }

    public function health(PaymentGateway $gateway): array
    {
        if (! $this->ready($gateway)) {
            return ['ok' => false, 'detail' => $this->cred($gateway, 'secret_key') === '' ? 'The secret key is not set for '.$gateway->mode().' mode.' : 'The key does not match '.$gateway->mode().' mode.'];
        }
        $response = $this->http(10)->withToken($this->cred($gateway, 'secret_key'))->get(self::API.'/v1/balance');
        if ($response->status() === 401) {
            return ['ok' => false, 'detail' => 'Stripe rejected the API key.'];
        }
        if (! $response->successful()) {
            return ['ok' => false, 'detail' => 'Stripe did not answer (HTTP '.$response->status().').'];
        }
        $note = $this->cred($gateway, 'webhook_secret') === '' ? ' The webhook signing secret is not set, so delayed payment methods only settle through the scheduled check.' : '';

        return ['ok' => true, 'detail' => 'Stripe accepted the API key.'.$note];
    }

    public function refundIsIdempotent(): bool
    {
        return true;
    }

    public function refund(Payment $payment, PaymentGateway $gateway, Refund $refund): array
    {
        if (! $payment->gateway_txn_id || ! str_starts_with($payment->gateway_txn_id, 'pi_')) {
            return ['status' => 'failed', 'ref' => null, 'reason' => 'The Stripe payment intent of this payment was not recorded, so it cannot be refunded through the API.'];
        }
        $response = $this->http()->withToken($this->cred($gateway, 'secret_key'))->withHeaders(['Idempotency-Key' => (string) $refund->idempotency_key])->asForm()->post(self::API.'/v1/refunds', [
            'payment_intent' => $payment->gateway_txn_id, 'amount' => MoneyMath::toMinor($refund->amount), 'reason' => 'requested_by_customer',
            'metadata' => ['refund_id' => $refund->id, 'payment_id' => $payment->id],
        ]);

        return $this->refundResult($response->status(), $response->json());
    }

    public function refundStatus(Payment $payment, PaymentGateway $gateway, Refund $refund): array
    {
        if (! $refund->gateway_ref) {
            return $this->refund($payment, $gateway, $refund); // same idempotency key: Stripe returns the original result
        }
        $response = $this->http()->withToken($this->cred($gateway, 'secret_key'))->get(self::API.'/v1/refunds/'.rawurlencode($refund->gateway_ref));

        return $this->refundResult($response->status(), $response->json());
    }

    /** @return array{status:'succeeded'|'processing'|'failed', ref:?string, reason?:string, raw?:array<string, mixed>} */
    private function refundResult(int $http, mixed $json): array
    {
        if (! is_array($json)) {
            throw new RuntimeException('Stripe gave no readable answer to the refund request (HTTP '.$http.').');
        }
        if (isset($json['error'])) {
            if ($http >= 500 || $http === 429) {
                throw new RuntimeException('Stripe could not take the refund request right now (HTTP '.$http.').');
            }

            return ['status' => 'failed', 'ref' => null, 'reason' => Str::limit((string) ($json['error']['message'] ?? 'Stripe refused the refund.'), 200, ''), 'raw' => ['error' => $json['error']['code'] ?? null]];
        }
        $raw = array_intersect_key($json, array_flip(['id', 'status', 'amount', 'currency', 'payment_intent', 'failure_reason']));

        return match ((string) ($json['status'] ?? '')) {
            'succeeded' => ['status' => 'succeeded', 'ref' => (string) $json['id'], 'raw' => $raw],
            'failed', 'canceled' => ['status' => 'failed', 'ref' => (string) ($json['id'] ?? ''), 'reason' => 'Stripe could not complete the refund'.(isset($json['failure_reason']) ? ' ('.$json['failure_reason'].')' : '').'.', 'raw' => $raw],
            default => ['status' => 'processing', 'ref' => (string) ($json['id'] ?? ''), 'raw' => $raw],
        };
    }

    private function keyMatchesMode(string $key, bool $test): bool
    {
        return $test ? (bool) preg_match('/^(sk|rk)_test_/', $key) : (bool) preg_match('/^(sk|rk)_live_/', $key);
    }

    /** Stripe's documented scheme: header "t=…,v1=…[,v1=…]"; signed string "t.body"; HMAC-SHA256; reject old timestamps. */
    public function signatureValid(string $body, string $header, string $secret, ?int $now = null): bool
    {
        if ($secret === '' || $header === '') {
            return false;
        }
        $t = null;
        $sigs = [];
        foreach (explode(',', $header) as $part) {
            [$k, $v] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($k === 't') {
                $t = $v;
            } elseif ($k === 'v1') {
                $sigs[] = $v;
            }
        }
        if ($t === null || ! ctype_digit($t) || $sigs === []) {
            return false;
        }
        if (abs(($now ?? time()) - (int) $t) > (int) config('nelsis.payments.webhook_tolerance_seconds', 300)) {
            return false;
        }
        $expected = hash_hmac('sha256', $t.'.'.$body, $secret);
        foreach ($sigs as $sig) {
            if (hash_equals($expected, $sig)) {
                return true;
            }
        }

        return false;
    }
}

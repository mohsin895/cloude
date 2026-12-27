<?php

declare(strict_types=1);

namespace App\Modules\Payments\Gateways;

use App\Core\Support\Money\MoneyMath;
use App\Modules\Payments\Gateways\Concerns\CallsProvider;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentGateway;
use App\Modules\Payments\Models\Refund;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * PayPal Checkout with the Orders v2 API. An order is created per attempt (idempotent on a request id) and the
 * customer approves it on paypal.com. Money moves only when we capture an approved order, and we do that from
 * the server — in verify(), after the customer returns or a CHECKOUT.ORDER.APPROVED webhook arrives — never
 * because of the browser redirect. Webhooks are verified by asking PayPal (verify-webhook-signature) with the
 * transmission headers and our webhook id. Refunds use the capture refund API with a request id.
 *
 * Status: written against PayPal's published reference (OpenAPI schemas) and tested against recorded
 * responses only. PayPal availability depends on the merchant's country; the supported-currency list is
 * PayPal's general list and must be checked against the merchant account.
 */
final class PayPalGateway implements ProviderGateway, RefundsViaProvider
{
    use CallsProvider;

    public static function credentialFields(): array
    {
        return [
            'client_id' => ['label' => 'Client ID', 'required' => true],
            'client_secret' => ['label' => 'Client secret', 'required' => true],
            'webhook_id' => ['label' => 'Webhook ID (from the app’s webhook in the PayPal developer dashboard)', 'required' => false],
        ];
    }

    public function supportedCurrencies(): array
    {
        return ['AUD', 'BRL', 'CAD', 'CHF', 'CNY', 'CZK', 'DKK', 'EUR', 'GBP', 'HKD', 'HUF', 'ILS', 'JPY', 'MXN', 'MYR', 'NOK', 'NZD', 'PHP', 'PLN', 'SEK', 'SGD', 'THB', 'TWD', 'USD'];
    }

    public function signsNotifications(): bool
    {
        return true;
    }

    public function ready(PaymentGateway $gateway): bool
    {
        return $this->hasCreds($gateway, ['client_id', 'client_secret']);
    }

    /** @return array{type:'redirect', url:string, provider_data:array<string, mixed>} */
    public function start(Payment $payment, PaymentGateway $gateway, array $ctx): array
    {
        $response = $this->authed($gateway)->withHeaders(['PayPal-Request-Id' => 'order:'.$payment->idempotency_key, 'Prefer' => 'return=representation'])->asJson()->post($this->base($gateway).'/v2/checkout/orders', [
            'intent' => 'CAPTURE',
            'purchase_units' => [[
                'reference_id' => 'default', 'custom_id' => $payment->reference, 'invoice_id' => $payment->reference, 'description' => Str::limit($ctx['description'], 120, ''),
                'amount' => ['currency_code' => $payment->currency, 'value' => $this->decimal($payment)],
            ]],
            'payment_source' => ['paypal' => ['experience_context' => [
                'brand_name' => 'Nelsis Cloud', 'shipping_preference' => 'NO_SHIPPING', 'user_action' => 'PAY_NOW',
                'return_url' => $ctx['return_url'], 'cancel_url' => $ctx['cancel_url'],
            ]]],
        ]);
        $json = $response->json();
        $url = '';
        foreach ((array) (is_array($json) ? ($json['links'] ?? []) : []) as $link) {
            if (in_array($link['rel'] ?? '', ['payer-action', 'approve'], true)) {
                $url = (string) ($link['href'] ?? '');
                break;
            }
        }
        if (! $response->successful() || ! is_array($json) || empty($json['id']) || $url === '' || ! str_starts_with($url, 'https://')) {
            throw new RuntimeException('PayPal did not create an order: '.Str::limit((string) (is_array($json) ? ($json['message'] ?? 'HTTP '.$response->status()) : 'HTTP '.$response->status()), 160, ''));
        }

        return ['type' => 'redirect', 'url' => $url, 'provider_data' => ['paypal_order_id' => (string) $json['id']]];
    }

    public function verify(Payment $payment, PaymentGateway $gateway, array $params): array
    {
        $id = (string) (($payment->provider_data ?? [])['paypal_order_id'] ?? '');
        if ($id === '') {
            return ['status' => 'pending'];
        }
        $order = $this->order($gateway, $id);
        $status = (string) ($order['status'] ?? '');

        if ($status === 'APPROVED') {
            // The customer approved: take the money now. The request id makes a repeated capture a no-op.
            $response = $this->authed($gateway)->withHeaders(['PayPal-Request-Id' => 'capture:'.$payment->idempotency_key, 'Prefer' => 'return=representation'])->asJson()
                ->withBody('{}', 'application/json')->post($this->base($gateway).'/v2/checkout/orders/'.rawurlencode($id).'/capture');
            $json = $response->json();
            if ($response->status() === 422 && is_array($json)) {
                $issue = (string) ($json['details'][0]['issue'] ?? '');
                if ($issue === 'ORDER_ALREADY_CAPTURED') {
                    $order = $this->order($gateway, $id);
                } elseif (in_array($issue, ['INSTRUMENT_DECLINED', 'PAYER_ACTION_REQUIRED'], true)) {
                    return ['status' => 'failed', 'reason' => 'PayPal could not take the payment from the chosen funding source.', 'raw' => ['issue' => $issue]];
                } else {
                    throw new RuntimeException('PayPal refused the capture: '.$issue);
                }
            } elseif (! $response->successful() || ! is_array($json)) {
                throw new RuntimeException('PayPal could not capture the order (HTTP '.$response->status().').');
            } else {
                $order = $json;
            }
            $status = (string) ($order['status'] ?? '');
        }

        $unit = (array) ($order['purchase_units'][0] ?? []);
        $capture = (array) ($unit['payments']['captures'][0] ?? []);
        $raw = ['order_id' => $id, 'order_status' => $status, 'capture_id' => $capture['id'] ?? null, 'capture_status' => $capture['status'] ?? null,
            'amount' => $capture['amount']['value'] ?? null, 'currency' => $capture['amount']['currency_code'] ?? null];

        if ($status === 'COMPLETED' && $capture !== []) {
            if (($capture['custom_id'] ?? $unit['custom_id'] ?? null) !== $payment->reference) {
                return ['status' => 'pending', 'review' => 'The provider returned a different transaction reference.', 'raw' => $raw];
            }
            $cs = (string) ($capture['status'] ?? '');
            if ($cs === 'COMPLETED') {
                $cur = strtoupper((string) ($capture['amount']['currency_code'] ?? ''));

                return ['status' => 'succeeded', 'txn_id' => (string) $capture['id'], 'currency' => $cur, 'amount_minor' => $this->minor((string) ($capture['amount']['value'] ?? ''), $cur) ?? -1, 'raw' => $raw];
            }
            if (in_array($cs, ['DECLINED', 'FAILED'], true)) {
                return ['status' => 'failed', 'reason' => 'PayPal declined the payment.', 'raw' => $raw];
            }

            return ['status' => 'pending', 'raw' => $raw]; // PENDING: held by PayPal; settles later
        }

        return match ($status) {
            'VOIDED' => ['status' => 'cancelled', 'reason' => 'The PayPal order was cancelled.', 'raw' => $raw],
            default => ['status' => 'pending', 'raw' => $raw], // CREATED / PAYER_ACTION_REQUIRED: the customer has not approved yet
        };
    }

    public function notification(Request $request, PaymentGateway $gateway): array
    {
        $body = $request->getContent();
        $event = json_decode($body, true);
        $event = is_array($event) ? $event : [];
        $type = (string) ($event['event_type'] ?? '');
        $resource = (array) ($event['resource'] ?? []);
        $base = ['event_id' => (string) ($event['id'] ?? ''), 'signature_valid' => $this->webhookValid($request, $gateway, $event), 'event_type' => $type, 'params' => [], 'reference' => null, 'livemode' => null];

        if (in_array($type, ['CHECKOUT.ORDER.APPROVED', 'PAYMENT.CAPTURE.COMPLETED', 'PAYMENT.CAPTURE.DENIED', 'PAYMENT.CAPTURE.PENDING'], true)) {
            $ref = $resource['custom_id'] ?? $resource['purchase_units'][0]['custom_id'] ?? null;

            return ['reference' => $ref ?: null] + $base;
        }
        if (in_array($type, ['PAYMENT.CAPTURE.REVERSED', 'CUSTOMER.DISPUTE.CREATED'], true)) {
            return ['reference' => ($resource['custom_id'] ?? null) ?: null, 'flag' => 'PayPal reported '.strtolower(str_replace('.', ' ', $type)).' on this payment.'] + $base;
        }

        return ['ignore' => true] + $base;
    }

    /** @param array<string, mixed> $event */
    private function webhookValid(Request $request, PaymentGateway $gateway, array $event): bool
    {
        $webhookId = $this->cred($gateway, 'webhook_id');
        $h = fn (string $name) => (string) $request->header($name);
        if ($webhookId === '' || $event === [] || $h('PAYPAL-TRANSMISSION-SIG') === '' || $h('PAYPAL-TRANSMISSION-ID') === '') {
            return false;
        }
        $certHost = (string) parse_url($h('PAYPAL-CERT-URL'), PHP_URL_HOST);
        if (! preg_match('/(^|\.)paypal\.com$/', $certHost)) {
            return false; // the certificate must come from PayPal
        }
        try {
            $response = $this->authed($gateway)->asJson()->post($this->base($gateway).'/v1/notifications/verify-webhook-signature', [
                'auth_algo' => $h('PAYPAL-AUTH-ALGO'), 'cert_url' => $h('PAYPAL-CERT-URL'), 'transmission_id' => $h('PAYPAL-TRANSMISSION-ID'),
                'transmission_sig' => $h('PAYPAL-TRANSMISSION-SIG'), 'transmission_time' => $h('PAYPAL-TRANSMISSION-TIME'), 'webhook_id' => $webhookId, 'webhook_event' => $event,
            ]);
        } catch (RuntimeException) {
            return false;
        }

        return $response->successful() && ($response->json('verification_status') === 'SUCCESS');
    }

    public function health(PaymentGateway $gateway): array
    {
        if (! $this->ready($gateway)) {
            return ['ok' => false, 'detail' => 'Client ID and secret are not set for '.$gateway->mode().' mode.'];
        }
        try {
            Cache::forget($this->tokenKey($gateway));
            $this->token($gateway);
        } catch (RuntimeException $e) {
            return ['ok' => false, 'detail' => $e->getMessage()];
        }
        $note = $this->cred($gateway, 'webhook_id') === '' ? ' The webhook ID is not set, so webhooks are rejected until it is.' : '';

        return ['ok' => true, 'detail' => 'PayPal issued an access token for these credentials.'.$note];
    }

    public function refundIsIdempotent(): bool
    {
        return true;
    }

    public function refund(Payment $payment, PaymentGateway $gateway, Refund $refund): array
    {
        if (! $payment->gateway_txn_id) {
            return ['status' => 'failed', 'ref' => null, 'reason' => 'The PayPal capture id of this payment was not recorded, so it cannot be refunded through the API.'];
        }
        $response = $this->authed($gateway)->withHeaders(['PayPal-Request-Id' => (string) $refund->idempotency_key, 'Prefer' => 'return=representation'])->asJson()
            ->post($this->base($gateway).'/v2/payments/captures/'.rawurlencode($payment->gateway_txn_id).'/refund', [
                'amount' => ['currency_code' => $refund->currency, 'value' => MoneyMath::toProviderDecimal($refund->amount)], 'note_to_payer' => Str::limit($refund->reason, 120, ''),
            ]);

        return $this->refundResult($response->status(), $response->json());
    }

    public function refundStatus(Payment $payment, PaymentGateway $gateway, Refund $refund): array
    {
        if (! $refund->gateway_ref) {
            return $this->refund($payment, $gateway, $refund); // same request id: PayPal returns the original result
        }
        $response = $this->authed($gateway)->get($this->base($gateway).'/v2/payments/refunds/'.rawurlencode($refund->gateway_ref));

        return $this->refundResult($response->status(), $response->json());
    }

    /** @return array{status:'succeeded'|'processing'|'failed', ref:?string, reason?:string, raw?:array<string, mixed>} */
    private function refundResult(int $http, mixed $json): array
    {
        if (! is_array($json)) {
            throw new RuntimeException('PayPal gave no readable answer to the refund request (HTTP '.$http.').');
        }
        if ($http >= 500 || $http === 429) {
            throw new RuntimeException('PayPal could not take the refund request right now (HTTP '.$http.').');
        }
        if ($http >= 400) {
            return ['status' => 'failed', 'ref' => null, 'reason' => Str::limit((string) ($json['details'][0]['description'] ?? $json['message'] ?? 'PayPal refused the refund.'), 200, ''), 'raw' => ['name' => $json['name'] ?? null]];
        }
        $raw = array_intersect_key($json, array_flip(['id', 'status', 'amount']));

        return match ((string) ($json['status'] ?? '')) {
            'COMPLETED' => ['status' => 'succeeded', 'ref' => (string) $json['id'], 'raw' => $raw],
            'FAILED', 'CANCELLED' => ['status' => 'failed', 'ref' => (string) ($json['id'] ?? ''), 'reason' => 'PayPal could not complete the refund.', 'raw' => $raw],
            default => ['status' => 'processing', 'ref' => (string) ($json['id'] ?? ''), 'raw' => $raw],
        };
    }

    /** @return array<string, mixed> */
    private function order(PaymentGateway $gateway, string $id): array
    {
        $response = $this->authed($gateway)->get($this->base($gateway).'/v2/checkout/orders/'.rawurlencode($id));
        $json = $response->json();
        if (! $response->successful() || ! is_array($json)) {
            throw new RuntimeException('PayPal could not be asked about the order (HTTP '.$response->status().').');
        }

        return $json;
    }

    private function authed(PaymentGateway $gateway): PendingRequest
    {
        return $this->http()->withToken($this->token($gateway));
    }

    private function token(PaymentGateway $gateway): string
    {
        $key = $this->tokenKey($gateway);
        $cached = Cache::get($key);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }
        $response = $this->http(15)->withBasicAuth($this->cred($gateway, 'client_id'), $this->cred($gateway, 'client_secret'))->asForm()->post($this->base($gateway).'/v1/oauth2/token', ['grant_type' => 'client_credentials']);
        $json = $response->json();
        if (! $response->successful() || ! is_array($json) || empty($json['access_token'])) {
            throw new RuntimeException('PayPal did not issue a token'.($response->status() === 401 ? ': the client ID or secret is wrong.' : ' (HTTP '.$response->status().').'));
        }
        Cache::put($key, (string) $json['access_token'], now()->addSeconds(max(60, (int) ($json['expires_in'] ?? 300) - 120)));

        return (string) $json['access_token'];
    }

    private function tokenKey(PaymentGateway $gateway): string
    {
        return 'paypal:token:'.$gateway->id.':'.$gateway->mode().':'.substr(hash('sha256', $this->cred($gateway, 'client_id').$this->cred($gateway, 'client_secret')), 0, 12);
    }

    private function base(PaymentGateway $gateway): string
    {
        return $gateway->test_mode ? 'https://api-m.sandbox.paypal.com' : 'https://api-m.paypal.com';
    }
}

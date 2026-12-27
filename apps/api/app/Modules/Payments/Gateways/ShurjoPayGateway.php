<?php

declare(strict_types=1);

namespace App\Modules\Payments\Gateways;

use App\Modules\Payments\Gateways\Concerns\CallsProvider;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentGateway;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * shurjoPay hosted checkout (Bangladesh): get a token, create the payment with /secret-pay, send the customer
 * to checkout_url, and confirm with /verification using shurjoPay's own order id (which we keep from the first
 * call, so a tampered return URL cannot name another payment). sp_code 1000 means paid.
 *
 * shurjoPay documents no webhook and no refund API: results are collected when the customer returns and by the
 * scheduled reconciliation, and refunds are sent by staff in the merchant panel and recorded here. The base URLs
 * are not stated on the published page; the defaults in config('nelsis.payments.shurjopay') are the ones their
 * SDKs use and must be confirmed with the account manager before use. Tested against recorded responses only.
 */
final class ShurjoPayGateway implements ProviderGateway
{
    use CallsProvider;

    public static function credentialFields(): array
    {
        return [
            'username' => ['label' => 'Merchant username', 'required' => true],
            'password' => ['label' => 'Merchant password', 'required' => true],
            'prefix' => ['label' => 'Order id prefix (2–5 letters or digits, e.g. NCL)', 'required' => false],
        ];
    }

    public function supportedCurrencies(): array
    {
        return ['BDT'];
    }

    public function signsNotifications(): bool
    {
        return false;
    }

    public function ready(PaymentGateway $gateway): bool
    {
        return $this->hasCreds($gateway, ['username', 'password']);
    }

    /** @return array{type:'redirect', url:string, provider_data:array<string, mixed>} */
    public function start(Payment $payment, PaymentGateway $gateway, array $ctx): array
    {
        [$token, $type, $store] = $this->token($gateway);
        $address = $ctx['customer']['address'] ?? [];
        $response = $this->http()->withHeaders(['Authorization' => $type.' '.$token])->asJson()->post($this->base($gateway).'/api/secret-pay', [
            'prefix' => $this->prefix($gateway), 'token' => $token, 'store_id' => $store,
            'return_url' => $ctx['return_url'], 'cancel_url' => $ctx['cancel_url'],
            'amount' => $this->decimal($payment), 'order_id' => $payment->reference, 'currency' => $payment->currency,
            'customer_name' => Str::limit($ctx['customer']['name'], 50, ''), 'customer_address' => Str::limit((string) ($address['line1'] ?? 'N/A'), 100, ''),
            'customer_email' => $ctx['customer']['email'], 'customer_phone' => $ctx['customer']['phone'] ?: 'N/A', 'customer_city' => (string) ($address['city'] ?? 'N/A'),
            'customer_post_code' => (string) ($address['postal_code'] ?? ''), 'client_ip' => request()?->ip() ?? '127.0.0.1',
        ]);
        $json = $response->json();
        $url = is_array($json) ? (string) ($json['checkout_url'] ?? '') : '';
        $orderId = is_array($json) ? (string) ($json['sp_order_id'] ?? '') : '';
        if (! $response->successful() || $url === '' || $orderId === '' || ! str_starts_with($url, 'https://')) {
            throw new RuntimeException('shurjoPay did not open a payment session (HTTP '.$response->status().').');
        }

        return ['type' => 'redirect', 'url' => $url, 'provider_data' => ['sp_order_id' => $orderId]];
    }

    public function verify(Payment $payment, PaymentGateway $gateway, array $params): array
    {
        $orderId = (string) (($payment->provider_data ?? [])['sp_order_id'] ?? '');
        if ($orderId === '') {
            return ['status' => 'pending']; // no payment was ever opened at shurjoPay
        }
        [$token, $type] = $this->token($gateway);
        $json = $this->http()->withHeaders(['Authorization' => $type.' '.$token])->asJson()->post($this->base($gateway).'/api/verification', ['order_id' => $orderId])->json();
        $tx = is_array($json) ? (array_is_list($json) ? ($json[0] ?? []) : $json) : [];
        if (! is_array($tx) || ! isset($tx['sp_code'])) {
            return ['status' => 'pending'];
        }
        $raw = array_intersect_key($tx, array_flip(['order_id', 'customer_order_id', 'amount', 'payable_amount', 'currency', 'sp_code', 'sp_message', 'sp_massage', 'bank_status', 'transaction_status', 'method', 'date_time']));
        $code = (string) $tx['sp_code'];

        if ($code === '1000') {
            if (! in_array($tx['customer_order_id'] ?? null, [$payment->reference, $this->prefix($gateway).$payment->reference], true) || ($tx['order_id'] ?? $orderId) !== $orderId) {
                return ['status' => 'pending', 'review' => 'The provider returned a different order reference.', 'raw' => $raw];
            }
            $currency = strtoupper((string) ($tx['currency'] ?? $payment->currency));

            return ['status' => 'succeeded', 'txn_id' => $orderId, 'currency' => $currency, 'amount_minor' => $this->minor((string) ($tx['amount'] ?? ''), $currency) ?? -1, 'raw' => $raw];
        }

        return match ($code) {
            '1001' => ['status' => 'failed', 'reason' => 'The payment was declined by the bank.', 'raw' => $raw],
            '1002' => ['status' => 'cancelled', 'reason' => 'The payment was cancelled.', 'raw' => $raw],
            default => ['status' => 'pending', 'raw' => $raw],
        };
    }

    public function notification(Request $request, PaymentGateway $gateway): array
    {
        return ['event_id' => '', 'signature_valid' => false, 'reference' => null, 'params' => []]; // shurjoPay sends none
    }

    public function health(PaymentGateway $gateway): array
    {
        if (! $this->ready($gateway)) {
            return ['ok' => false, 'detail' => 'Username and password are not set for '.$gateway->mode().' mode.'];
        }
        try {
            Cache::forget($this->tokenKey($gateway));
            $this->token($gateway);
        } catch (RuntimeException $e) {
            return ['ok' => false, 'detail' => $e->getMessage()];
        }

        return ['ok' => true, 'detail' => 'shurjoPay issued an access token for these credentials.'];
    }

    /** @return array{0:string, 1:string, 2:string} token, token type, store id */
    private function token(PaymentGateway $gateway): array
    {
        $cached = Cache::get($this->tokenKey($gateway));
        if (is_array($cached) && count($cached) === 3) {
            return $cached;
        }
        $response = $this->http()->asJson()->post($this->base($gateway).'/api/get_token', ['username' => $this->cred($gateway, 'username'), 'password' => $this->cred($gateway, 'password')]);
        $json = $response->json();
        if (! $response->successful() || ! is_array($json) || empty($json['token']) || empty($json['store_id'])) {
            throw new RuntimeException('shurjoPay did not issue a token: '.Str::limit((string) (is_array($json) ? ($json['message'] ?? 'check the username and password') : 'HTTP '.$response->status()), 120, ''));
        }
        $result = [(string) $json['token'], (string) ($json['token_type'] ?? 'Bearer'), (string) $json['store_id']];
        Cache::put($this->tokenKey($gateway), $result, now()->addMinutes(10)); // their page says tokens last 15 minutes

        return $result;
    }

    private function tokenKey(PaymentGateway $gateway): string
    {
        return 'shurjopay:token:'.$gateway->id.':'.$gateway->mode().':'.substr(hash('sha256', $this->cred($gateway, 'username').$this->cred($gateway, 'password')), 0, 12);
    }

    private function prefix(PaymentGateway $gateway): string
    {
        $p = preg_replace('/[^A-Za-z0-9]/', '', $this->cred($gateway, 'prefix')) ?? '';

        return $p !== '' ? substr($p, 0, 5) : 'NCL';
    }

    private function base(PaymentGateway $gateway): string
    {
        return rtrim((string) config('nelsis.payments.shurjopay.'.($gateway->test_mode ? 'sandbox_url' : 'live_url')), '/');
    }
}

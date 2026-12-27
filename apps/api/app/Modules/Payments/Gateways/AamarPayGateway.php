<?php

declare(strict_types=1);

namespace App\Modules\Payments\Gateways;

use App\Modules\Payments\Gateways\Concerns\CallsProvider;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentGateway;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * aamarPay hosted checkout (Bangladesh): POST the payment to /jsonpost.php, send the customer to the returned
 * payment_url, and confirm the result with the Search Transaction API (trxcheck) by our own transaction id.
 * Their redirects and notifications are not signed, so they only prompt a query; the query decides.
 *
 * No refund API is documented for aamarPay, so refunds to the original method are sent by staff in the
 * aamarPay merchant panel and recorded here. Status: written against the published reference and tested
 * against recorded responses only. Which amount field holds the charged amount for a non-BDT payment is not
 * stated; the adapter compares the one that matches the response currency and holds the payment for review
 * if it does not equal what we asked for.
 */
final class AamarPayGateway implements ProviderGateway
{
    use CallsProvider;

    public static function credentialFields(): array
    {
        return ['store_id' => ['label' => 'Store ID', 'required' => true], 'signature_key' => ['label' => 'Signature key', 'required' => true]];
    }

    public function supportedCurrencies(): array
    {
        return ['BDT', 'USD'];
    }

    public function signsNotifications(): bool
    {
        return false;
    }

    public function ready(PaymentGateway $gateway): bool
    {
        return $this->hasCreds($gateway, ['store_id', 'signature_key']);
    }

    /** @return array{type:'redirect', url:string} */
    public function start(Payment $payment, PaymentGateway $gateway, array $ctx): array
    {
        $address = $ctx['customer']['address'] ?? [];
        $response = $this->http()->asJson()->post($this->base($gateway).'/jsonpost.php', [
            'store_id' => $this->cred($gateway, 'store_id'), 'signature_key' => $this->cred($gateway, 'signature_key'),
            'tran_id' => $payment->reference, 'amount' => $this->decimal($payment), 'currency' => $payment->currency,
            'desc' => Str::limit($ctx['description'], 200, ''),
            'cus_name' => Str::limit($ctx['customer']['name'], 50, ''), 'cus_email' => $ctx['customer']['email'], 'cus_phone' => $ctx['customer']['phone'] ?: 'N/A',
            'cus_add1' => Str::limit((string) ($address['line1'] ?? 'N/A'), 50, ''), 'cus_city' => (string) ($address['city'] ?? 'N/A'),
            'cus_postcode' => (string) ($address['postal_code'] ?? ''), 'cus_country' => (string) ($address['country'] ?? 'BD'),
            'success_url' => $ctx['callbacks']['success'], 'fail_url' => $ctx['callbacks']['fail'], 'cancel_url' => $ctx['callbacks']['cancel'], 'type' => 'json',
        ]);
        $json = $response->json();
        $url = is_array($json) ? (string) ($json['payment_url'] ?? '') : '';
        if (! $response->successful() || $url === '' || ! str_starts_with($url, 'https://')) {
            throw new RuntimeException('aamarPay did not open a payment session (HTTP '.$response->status().').');
        }

        return ['type' => 'redirect', 'url' => $url];
    }

    public function verify(Payment $payment, PaymentGateway $gateway, array $params): array
    {
        $tx = $this->http()->get($this->base($gateway).'/api/v1/trxcheck/request.php', [
            'request_id' => $payment->reference, 'store_id' => $this->cred($gateway, 'store_id'), 'signature_key' => $this->cred($gateway, 'signature_key'), 'type' => 'json',
        ])->json();
        if (! is_array($tx) || ! isset($tx['pay_status'])) {
            return ['status' => 'pending']; // nothing recorded yet (the customer has not paid) or an answer we cannot read
        }
        $raw = array_intersect_key($tx, array_flip(['pg_txnid', 'mer_txnid', 'bank_trxid', 'pay_status', 'status_code', 'status_title', 'amount', 'amount_bdt', 'amount_currency', 'currency', 'currency_merchant', 'rec_amount', 'payment_type', 'payment_processor', 'risk_level', 'risk_title', 'date_processed']));
        $code = (string) ($tx['status_code'] ?? '');
        $pay = strtolower((string) $tx['pay_status']);

        if ($pay === 'successful' && $code === '2') {
            if (($tx['mer_txnid'] ?? null) !== $payment->reference) {
                return ['status' => 'pending', 'review' => 'The provider returned a different transaction reference.', 'raw' => $raw];
            }
            $currency = strtoupper((string) ($tx['currency'] ?? $payment->currency));
            // BDT payments report the amount in "amount"; a foreign-currency payment also reports "amount_currency".
            $amount = (string) (($currency !== 'BDT' ? ($tx['amount_currency'] ?? null) : null) ?? $tx['amount'] ?? '');

            return ['status' => 'succeeded', 'txn_id' => (string) ($tx['pg_txnid'] ?? ''), 'currency' => $currency, 'amount_minor' => $this->minor($amount, $currency) ?? -1, 'raw' => $raw];
        }

        return match (true) {
            $pay === 'failed' || $code === '7' => ['status' => 'failed', 'reason' => 'The payment was declined.', 'raw' => $raw],
            $code === '3' => ['status' => 'cancelled', 'reason' => 'The payment session expired before it was paid.', 'raw' => $raw],
            default => ['status' => 'pending', 'raw' => $raw],
        };
    }

    public function notification(Request $request, PaymentGateway $gateway): array
    {
        $tran = (string) $request->input('mer_txnid', '');

        return ['event_id' => 'tran:'.$tran.':'.$request->input('pg_txnid', '').':'.$request->input('pay_status', ''), 'signature_valid' => $tran !== '',
            'reference' => $tran ?: null, 'params' => [], 'event_type' => (string) $request->input('pay_status', '') ?: null];
    }

    public function health(PaymentGateway $gateway): array
    {
        if (! $this->ready($gateway)) {
            return ['ok' => false, 'detail' => 'Store ID and signature key are not set for '.$gateway->mode().' mode.'];
        }
        $response = $this->http(10)->get($this->base($gateway).'/api/v1/trxcheck/request.php', [
            'request_id' => 'NCLHEALTHCHECK', 'store_id' => $this->cred($gateway, 'store_id'), 'signature_key' => $this->cred($gateway, 'signature_key'), 'type' => 'json',
        ]);

        // aamarPay documents no call that only checks credentials, so this proves reachability and a readable answer.
        return $response->successful() && is_array($response->json())
            ? ['ok' => true, 'detail' => 'aamarPay answered. (Its API has no credentials-only check, so the keys are proven by the first sandbox payment.)']
            : ['ok' => false, 'detail' => 'aamarPay did not answer (HTTP '.$response->status().').'];
    }

    private function base(PaymentGateway $gateway): string
    {
        return $gateway->test_mode ? 'https://sandbox.aamarpay.com' : 'https://secure.aamarpay.com';
    }
}

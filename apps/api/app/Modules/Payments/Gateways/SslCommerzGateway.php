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
 * SSLCommerz hosted checkout (cards, mobile banking, internet banking in Bangladesh), written against
 * SSLCommerz's published v4 API: create a session, send the customer to GatewayPageURL, then confirm
 * every result with the Order Validation API (or the transaction query API when no val_id came back).
 * Refunds use their refund API (the store's public IP must be registered with SSLCommerz for live use).
 *
 * Status: built and tested against recorded API responses only, never against a live or sandbox account.
 * It stays disabled until store credentials are entered in the admin console, and a full payment must
 * be run in SSLCommerz's sandbox before it can be switched to live.
 */
final class SslCommerzGateway implements ProviderGateway, RefundsViaProvider
{
    use CallsProvider;

    public static function credentialFields(): array
    {
        return ['store_id' => ['label' => 'Store ID', 'required' => true], 'store_password' => ['label' => 'Store password', 'required' => true]];
    }

    public function supportedCurrencies(): array
    {
        return ['BDT', 'USD', 'EUR', 'GBP', 'SGD', 'INR', 'MYR'];
    }

    public function signsNotifications(): bool
    {
        return false;
    }

    public function ready(PaymentGateway $gateway): bool
    {
        return $this->hasCreds($gateway, ['store_id', 'store_password']);
    }

    /** @return array{type:'redirect', url:string, provider_data:array<string, mixed>} */
    public function start(Payment $payment, PaymentGateway $gateway, array $ctx): array
    {
        $address = $ctx['customer']['address'] ?? [];
        $response = $this->http()->asForm()->post($this->base($gateway).'/gwprocess/v4/api.php', [
            'store_id' => $this->cred($gateway, 'store_id'), 'store_passwd' => $this->cred($gateway, 'store_password'),
            'total_amount' => $this->decimal($payment), 'currency' => $payment->currency, 'tran_id' => $payment->reference,
            'success_url' => $ctx['callbacks']['success'], 'fail_url' => $ctx['callbacks']['fail'], 'cancel_url' => $ctx['callbacks']['cancel'], 'ipn_url' => $ctx['notify_url'],
            'cus_name' => Str::limit($ctx['customer']['name'], 50, ''), 'cus_email' => $ctx['customer']['email'], 'cus_phone' => $ctx['customer']['phone'] ?: 'N/A',
            'cus_add1' => Str::limit((string) ($address['line1'] ?? 'N/A'), 50, ''), 'cus_city' => (string) ($address['city'] ?? 'N/A'),
            'cus_postcode' => (string) ($address['postal_code'] ?? ''), 'cus_country' => (string) ($address['country'] ?? 'BD'),
            'shipping_method' => 'NO', 'num_of_item' => 1, 'product_name' => Str::limit($ctx['description'], 250, ''),
            'product_category' => 'Cloud services', 'product_profile' => 'non-physical-goods',
        ]);
        $json = $response->json() ?? [];
        if (! $response->successful() || ($json['status'] ?? '') !== 'SUCCESS' || empty($json['GatewayPageURL'])) {
            throw new RuntimeException('SSLCommerz did not open a payment session: '.($json['failedreason'] ?? 'HTTP '.$response->status()));
        }

        return ['type' => 'redirect', 'url' => (string) $json['GatewayPageURL'], 'provider_data' => ['sessionkey' => $json['sessionkey'] ?? null]];
    }

    public function verify(Payment $payment, PaymentGateway $gateway, array $params): array
    {
        $auth = ['store_id' => $this->cred($gateway, 'store_id'), 'store_passwd' => $this->cred($gateway, 'store_password'), 'format' => 'json'];
        $valId = isset($params['val_id']) && is_string($params['val_id']) && $params['val_id'] !== '' ? $params['val_id'] : null;

        if ($valId) {
            $tx = $this->http()->get($this->base($gateway).'/validator/api/validationserverAPI.php', $auth + ['val_id' => $valId, 'v' => 1])->json() ?? [];
        } else {
            $list = $this->http()->get($this->base($gateway).'/validator/api/merchantTransIDvalidationAPI.php', $auth + ['tran_id' => $payment->reference])->json() ?? [];
            $rows = collect($list['element'] ?? []);
            $tx = $rows->first(fn ($r) => in_array($r['status'] ?? '', ['VALID', 'VALIDATED'], true)) ?? $rows->first() ?? [];
        }
        $status = strtoupper((string) ($tx['status'] ?? ''));
        $raw = array_intersect_key($tx, array_flip(['status', 'tran_id', 'val_id', 'amount', 'currency', 'currency_type', 'currency_amount', 'bank_tran_id', 'card_type', 'risk_level', 'risk_title', 'tran_date']));

        if (in_array($status, ['VALID', 'VALIDATED'], true)) {
            if (($tx['tran_id'] ?? null) !== $payment->reference) {
                return ['status' => 'pending', 'review' => 'The provider returned a different transaction reference.', 'raw' => $raw];
            }
            $currency = strtoupper((string) ($tx['currency_type'] ?? $tx['currency'] ?? ''));
            $amount = (string) ($tx['currency_amount'] ?? $tx['amount'] ?? '0');
            $result = ['status' => 'succeeded', 'txn_id' => (string) ($tx['bank_tran_id'] ?? $tx['val_id'] ?? $valId), 'currency' => $currency,
                'amount_minor' => $this->minor($amount, $currency ?: $payment->currency) ?? -1, 'raw' => $raw];
            if ((string) ($tx['risk_level'] ?? '0') === '1') {
                return ['status' => 'pending', 'review' => 'SSLCommerz flagged this payment as risky: '.($tx['risk_title'] ?? 'no reason given').'.'] + $result;
            }

            return $result;
        }

        return match ($status) {
            'FAILED', 'INVALID_TRANSACTION' => ['status' => 'failed', 'reason' => 'The payment was declined.', 'raw' => $raw],
            'CANCELLED' => ['status' => 'cancelled', 'reason' => 'The payment was cancelled.', 'raw' => $raw],
            default => ['status' => 'pending', 'raw' => $raw],
        };
    }

    public function notification(Request $request, PaymentGateway $gateway): array
    {
        // IPNs are not trusted as-is: verify() confirms each one with the validation API. The IPN's own hash
        // (verify_sign) is recorded for staff but does not decide anything, because the validation API does.
        $valId = (string) $request->input('val_id', '');
        $tran = (string) $request->input('tran_id', '');

        return ['event_id' => $valId !== '' ? 'val:'.$valId : 'tran:'.$tran.':'.$request->input('status', ''), 'signature_valid' => $tran !== '',
            'reference' => $tran ?: null, 'params' => ['val_id' => $valId], 'event_type' => (string) $request->input('status', '') ?: null];
    }

    public function health(PaymentGateway $gateway): array
    {
        if (! $this->ready($gateway)) {
            return ['ok' => false, 'detail' => 'Store ID and password are not set for '.$gateway->mode().' mode.'];
        }
        $response = $this->http(10)->get($this->base($gateway).'/validator/api/merchantTransIDvalidationAPI.php', [
            'store_id' => $this->cred($gateway, 'store_id'), 'store_passwd' => $this->cred($gateway, 'store_password'), 'format' => 'json', 'tran_id' => 'NCLHEALTHCHECK',
        ]);
        $json = $response->json();
        if (! $response->successful() || ! is_array($json)) {
            return ['ok' => false, 'detail' => 'SSLCommerz did not answer (HTTP '.$response->status().').'];
        }

        return array_key_exists('no_of_trans_found', $json)
            ? ['ok' => true, 'detail' => 'SSLCommerz answered the transaction query.']
            : ['ok' => false, 'detail' => 'SSLCommerz answered, but not as a transaction query would: '.Str::limit((string) ($json['status'] ?? $json['message'] ?? $json['APIConnect'] ?? 'check the store ID and password'), 120, '')];
    }

    public function refundIsIdempotent(): bool
    {
        return false; // the refund id is unique on their side, but a lost answer leaves no reference to ask about
    }

    public function refund(Payment $payment, PaymentGateway $gateway, Refund $refund): array
    {
        $bank = (string) (($payment->raw_payload ?? [])['bank_tran_id'] ?? '');
        if ($bank === '') {
            return ['status' => 'failed', 'ref' => null, 'reason' => 'The SSLCommerz bank transaction id of this payment was not recorded, so it cannot be refunded through the API.'];
        }
        $response = $this->http()->get($this->base($gateway).'/validator/api/merchantTransIDvalidationAPI.php', [
            'store_id' => $this->cred($gateway, 'store_id'), 'store_passwd' => $this->cred($gateway, 'store_password'), 'format' => 'json',
            'bank_tran_id' => $bank, 'refund_trans_id' => substr(str_replace('-', '', (string) $refund->idempotency_key), 0, 30), 'refund_amount' => MoneyMath::toProviderDecimal($refund->amount),
            'refund_remarks' => Str::limit($refund->reason, 250, ''), 'refe_id' => $payment->reference,
        ]);
        $json = $response->json();
        if (! is_array($json) || $response->serverError()) {
            // Their answer is missing or unreadable, so we cannot tell whether the refund was taken. Never treat that as a refusal.
            throw new RuntimeException('SSLCommerz gave no readable answer to the refund request (HTTP '.$response->status().').');
        }

        return $this->refundResult($json);
    }

    public function refundStatus(Payment $payment, PaymentGateway $gateway, Refund $refund): array
    {
        if (! $refund->gateway_ref) {
            return ['status' => 'processing', 'ref' => null];
        }
        $json = $this->http()->get($this->base($gateway).'/validator/api/merchantTransIDvalidationAPI.php', [
            'store_id' => $this->cred($gateway, 'store_id'), 'store_passwd' => $this->cred($gateway, 'store_password'), 'format' => 'json', 'refund_ref_id' => $refund->gateway_ref,
        ])->json() ?? [];

        return match (strtolower((string) ($json['status'] ?? ''))) {
            'refunded' => ['status' => 'succeeded', 'ref' => $refund->gateway_ref, 'raw' => $json],
            'cancelled' => ['status' => 'failed', 'ref' => $refund->gateway_ref, 'reason' => 'SSLCommerz cancelled the refund.', 'raw' => $json],
            default => ['status' => 'processing', 'ref' => $refund->gateway_ref, 'raw' => $json],
        };
    }

    /** @param array<string, mixed> $json @return array{status:'succeeded'|'processing'|'failed', ref:?string, reason?:string, raw?:array<string, mixed>} */
    private function refundResult(array $json): array
    {
        $ref = isset($json['refund_ref_id']) ? (string) $json['refund_ref_id'] : null;

        return match (strtolower((string) ($json['status'] ?? ''))) {
            'success' => ['status' => 'processing', 'ref' => $ref, 'raw' => $json], // accepted; the query confirms it is paid out
            'processing' => ['status' => 'processing', 'ref' => $ref, 'raw' => $json],
            default => ['status' => 'failed', 'ref' => $ref, 'reason' => 'SSLCommerz refused the refund: '.Str::limit((string) ($json['errorReason'] ?? 'no reason given'), 200, ''), 'raw' => $json],
        };
    }

    private function base(PaymentGateway $gateway): string
    {
        return $gateway->test_mode ? 'https://sandbox.sslcommerz.com' : 'https://securepay.sslcommerz.com';
    }
}

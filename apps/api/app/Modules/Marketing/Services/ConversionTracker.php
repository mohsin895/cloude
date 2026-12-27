<?php

declare(strict_types=1);

namespace App\Modules\Marketing\Services;

use App\Core\Support\Money\MoneyMath;
use App\Modules\Integrations\Models\IntegrationConnection;
use App\Modules\Management\Services\SettingsRegistry;
use App\Modules\Marketing\Jobs\SendAdConversion;
use App\Modules\Marketing\Models\AdConversion;
use App\Modules\Orders\Models\Order;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Turns a verified payment into server-side conversion events, under these rules:
 *  - only after the order is really paid (called from the payment-verified path, never from a browser redirect);
 *  - only when tracking is switched on, the destination has an enabled connection, and the visitor agreed at checkout
 *    (analytics for GA4, marketing for Meta); a visitor who declined produces no row and no request;
 *  - one row per (destination, event id): a retried callback or a second worker cannot report the same sale twice;
 *  - failures here are reported but never stop the payment from being recorded.
 */
final class ConversionTracker
{
    /** The browser sends the same id as eventID so the platform can match the browser and server copies of one purchase. */
    public static function purchaseEventId(Order $order): string
    {
        return 'purchase_'.$order->id;
    }

    public function orderPaid(Order $order): void
    {
        try {
            if (! (bool) SettingsRegistry::get('tracking', 'enabled')) {
                return;
            }
            $t = (array) ($order->tracking ?? []);
            $consent = ['analytics' => (bool) ($t['consent']['analytics'] ?? false), 'marketing' => (bool) ($t['consent']['marketing'] ?? false)];
            $wanted = [
                'ga4' => ['provider' => 'ga4', 'ok' => $consent['analytics'] && ! empty($t['ga_client_id']) && $this->id('ga4_id') !== null],
                'meta' => ['provider' => 'meta-ads', 'ok' => $consent['marketing'] && $this->id('meta_pixel_id') !== null],
            ];
            foreach ($wanted as $destination => $w) {
                if (! $w['ok']) {
                    continue;
                }
                $c = IntegrationConnection::query()->where('enabled', true)->whereHas('provider', fn ($q) => $q->where('slug', $w['provider']))->first();
                if (! $c) {
                    continue;
                }
                $row = AdConversion::query()->firstOrCreate(
                    ['destination' => $destination, 'event_id' => self::purchaseEventId($order)],
                    ['event_name' => 'purchase', 'order_id' => $order->id, 'status' => 'pending', 'consent' => $consent, 'sandbox' => $c->environment !== 'production'],
                );
                if ($row->wasRecentlyCreated) {
                    // The payment is already committed here. A queue outage must not turn it into an error: the row stays pending and
                    // `ads:resend-pending` (scheduled) picks it up.
                    DB::afterCommit(function () use ($row) {
                        try {
                            SendAdConversion::dispatch($row->id);
                        } catch (Throwable $e) {
                            report($e);
                        }
                    });
                }
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** @return array{value: string, currency: string, transaction_id: string} */
    public function purchaseFacts(Order $order): array
    {
        return ['value' => MoneyMath::toDecimalString($order->total), 'currency' => (string) $order->currency, 'transaction_id' => (string) $order->number];
    }

    public function id(string $key): ?string
    {
        $v = SettingsRegistry::get('tracking', $key);

        return is_string($v) && $v !== '' ? $v : null;
    }

    /** Meta and Google match on the SHA-256 of normalised values; the plain value is never sent. */
    public static function hash(?string $value, string $kind): ?string
    {
        $v = trim(mb_strtolower((string) $value));
        if ($kind === 'phone') {
            $v = preg_replace('/\D+/', '', $v) ?? '';
        }

        return $v === '' ? null : hash('sha256', $v);
    }
}

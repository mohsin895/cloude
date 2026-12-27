<?php

declare(strict_types=1);

namespace App\Modules\Marketing\Jobs;

use App\Modules\Integrations\Models\IntegrationConnection;
use App\Modules\Integrations\Services\IntegrationLogger;
use App\Modules\Marketing\Models\AdConversion;
use App\Modules\Marketing\Services\ConversionTracker;
use App\Modules\Orders\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Sends one conversion. GA4 uses the Measurement Protocol; a sandbox connection goes to Google's debug endpoint, which validates the payload and
 * records nothing. Meta uses the Conversions API; a sandbox connection adds the test event code so events show only in Events Manager's test tab.
 * 4xx answers (bad payload, bad credentials) are final; timeouts, 429 and 5xx are retried with a growing delay.
 */
final class SendAdConversion implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    public int $timeout = 30;

    /** @var list<int> */
    public array $backoff = [30, 120, 600, 1800];

    public function __construct(public readonly string $conversionId)
    {
        $this->onQueue('webhooks');
    }

    public function handle(ConversionTracker $tracker, IntegrationLogger $log): void
    {
        $row = AdConversion::query()->find($this->conversionId);
        if (! $row || $row->status === 'sent') {
            return;
        }
        $order = Order::query()->find($row->order_id);
        $slug = $row->destination === 'ga4' ? 'ga4' : 'meta-ads';
        $c = IntegrationConnection::query()->where('enabled', true)->whereHas('provider', fn ($q) => $q->where('slug', $slug))->first();
        if (! $order || ! $c) {
            $row->forceFill(['status' => 'skipped', 'last_error' => ! $order ? 'order no longer exists' : 'connection disabled or removed'])->save();

            return;
        }
        $row->forceFill(['attempts' => $row->attempts + 1, 'sandbox' => $c->environment !== 'production'])->save();
        $started = microtime(true);
        try {
            $response = $row->destination === 'ga4' ? $this->ga4($tracker, $order, $row, $c) : $this->meta($tracker, $order, $row, $c);
        } catch (ConnectionException $e) {
            $row->forceFill(['last_error' => 'network error'])->save();
            $log->write($c, 'outbound', 'conversion.send', 'warning', 'Network error sending conversion; will retry.', ['conversion' => $row->id]);
            throw new RuntimeException('network error'); // no previous exception: its message would carry the request URL, which holds the API secret
        }
        $ms = (int) round((microtime(true) - $started) * 1000);
        $code = $response->status();
        $problems = $row->destination === 'ga4' && $row->sandbox ? (array) ($response->json('validationMessages') ?? []) : [];
        if ($response->successful() && $problems === []) {
            $row->forceFill(['status' => 'sent', 'response_code' => $code, 'sent_at' => now(), 'last_error' => null])->save();
            $log->write($c, 'outbound', 'conversion.sent', 'info', ucfirst($row->destination).' conversion accepted'.($row->sandbox ? ' (sandbox/validation).' : '.'), ['conversion' => $row->id, 'event_id' => $row->event_id], $code, $ms);

            return;
        }
        $error = $problems !== [] ? 'validation: '.mb_substr((string) ($problems[0]['description'] ?? 'invalid payload'), 0, 200) : 'HTTP '.$code;
        $row->forceFill(['response_code' => $code, 'last_error' => $error])->save();
        $log->write($c, 'outbound', 'conversion.rejected', 'error', 'Conversion was not accepted: '.$error, ['conversion' => $row->id], $code, $ms);
        if ($problems !== [] || ($code >= 400 && $code < 500 && $code !== 429)) {
            $row->forceFill(['status' => 'failed'])->save(); // final: retrying an invalid request cannot succeed

            return;
        }
        throw new RuntimeException($error); // 429 / 5xx: retry
    }

    public function failed(): void
    {
        AdConversion::query()->whereKey($this->conversionId)->where('status', '!=', 'sent')->update(['status' => 'failed']);
    }

    private function ga4(ConversionTracker $tracker, Order $order, AdConversion $row, IntegrationConnection $c): Response
    {
        $t = (array) $order->tracking;
        $path = $row->sandbox ? '/debug/mp/collect' : '/mp/collect';
        $marketing = (bool) ($t['consent']['marketing'] ?? false);
        $body = [
            'client_id' => (string) $t['ga_client_id'],
            'consent' => ['ad_user_data' => $marketing ? 'GRANTED' : 'DENIED', 'ad_personalization' => $marketing ? 'GRANTED' : 'DENIED'],
            'events' => [['name' => 'purchase', 'params' => ['transaction_id' => $tracker->purchaseFacts($order)['transaction_id'], 'currency' => $order->currency, 'value' => (float) $tracker->purchaseFacts($order)['value'], 'engagement_time_msec' => 1]]],
        ];

        return Http::timeout(10)->acceptJson()->asJson()
            ->post('https://www.google-analytics.com'.$path.'?'.http_build_query(['measurement_id' => $tracker->id('ga4_id'), 'api_secret' => (string) ($c->credentials['api_secret'] ?? '')]), $body);
    }

    private function meta(ConversionTracker $tracker, Order $order, AdConversion $row, IntegrationConnection $c): Response
    {
        $t = (array) $order->tracking;
        $contact = (array) $order->contact;
        $facts = $tracker->purchaseFacts($order);
        $user = array_filter([
            'em' => ($h = ConversionTracker::hash($contact['email'] ?? null, 'email')) ? [$h] : null,
            'ph' => ($h = ConversionTracker::hash($contact['phone'] ?? null, 'phone')) ? [$h] : null,
            'country' => ($h = ConversionTracker::hash($order->country, 'country')) ? [$h] : null,
            'client_ip_address' => $order->ip ? (string) $order->ip : null,
            'client_user_agent' => $order->user_agent,
            'fbp' => $t['fbp'] ?? null,
            'fbc' => $t['fbc'] ?? null,
        ]);
        $event = array_filter([
            'event_name' => 'Purchase', 'event_time' => ($order->paid_at ?? now())->getTimestamp(), 'event_id' => $row->event_id, 'action_source' => 'website',
            'event_source_url' => $t['source_url'] ?? null, 'user_data' => $user,
            'custom_data' => ['currency' => $facts['currency'], 'value' => (float) $facts['value'], 'order_id' => $facts['transaction_id']],
        ]);
        $payload = ['data' => [$event]];
        if ($row->sandbox && ($code = $tracker->id('meta_test_event_code'))) {
            $payload['test_event_code'] = $code;
        }
        $version = $c->api_version ?: 'v21.0';

        return Http::timeout(10)->acceptJson()->asJson()->withToken((string) ($c->credentials['access_token'] ?? ''))
            ->post("https://graph.facebook.com/{$version}/{$tracker->id('meta_pixel_id')}/events", $payload);
    }
}

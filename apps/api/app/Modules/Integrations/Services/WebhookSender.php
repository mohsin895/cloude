<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Services;

use App\Core\Exceptions\ApiException;
use App\Modules\Integrations\Models\WebhookDelivery;
use App\Modules\Integrations\Models\WebhookEndpoint;
use App\Modules\Management\Services\SettingsRegistry;
use Illuminate\Support\Facades\Http;

/**
 * Sends one delivery. The body is signed with the endpoint's secret (HMAC-SHA256 over "timestamp.body") so the receiver can verify
 * who sent it and that it is fresh. Redirects are never followed, the target is re-checked and pinned at send time, and neither
 * the receiver's reply body nor the secret is stored.
 */
final class WebhookSender
{
    /** Minutes to wait after attempt N fails (attempt 1 → 1 min, 2 → 5 min …). */
    private const BACKOFF = [1, 5, 30, 120, 360, 1440, 1440, 1440, 1440, 1440, 1440, 1440];

    public function __construct(private readonly AlertService $alerts, private readonly IntegrationLogger $logger) {}

    public static function sign(string $secret, int $timestamp, string $body): string
    {
        return hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }

    public function attempt(WebhookDelivery $d): WebhookDelivery
    {
        $d->loadMissing('endpoint');
        $e = $d->endpoint;
        $body = json_encode($d->payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
        $ts = time();
        $started = microtime(true);
        $status = null;
        $error = null;
        try {
            $target = UrlGuard::check($e->url);
            $res = Http::withHeaders([
                'Content-Type' => 'application/json', 'User-Agent' => (string) config('nelsis.integrations.webhook_user_agent'),
                'Nelsis-Event' => $d->event_type, 'Nelsis-Delivery' => $d->id, 'Nelsis-Signature' => "t={$ts},v1=".self::sign($e->secret, $ts, $body),
            ])->timeout(max(2, SettingsRegistry::int('integrations', 'webhook_timeout_seconds')))->connectTimeout(5)->withoutRedirecting()
                ->withOptions(['curl' => [CURLOPT_RESOLVE => ["{$target['host']}:{$target['port']}:{$target['ip']}"]]])
                ->withBody($body, 'application/json')->post($e->url);
            $status = $res->status();
        } catch (ApiException $x) {
            $error = $x->getMessage();
        } catch (\Throwable $x) {
            $error = 'No answer: '.mb_substr(SecretRedactor::text($x->getMessage(), [$e->secret]), 0, 160);
        }
        $ms = (int) round((microtime(true) - $started) * 1000);
        $ok = $status !== null && $status >= 200 && $status < 300;
        $attempts = $d->attempts + 1;
        $max = max(1, SettingsRegistry::int('integrations', 'webhook_max_attempts'));
        $gone = $status === 410;
        if ($ok) {
            $d->forceFill(['status' => 'delivered', 'attempts' => $attempts, 'last_status_code' => $status, 'last_error' => null, 'last_duration_ms' => $ms, 'delivered_at' => now(), 'next_attempt_at' => null])->save();
            $e->forceFill(['consecutive_failures' => 0, 'last_success_at' => now()])->save();
        } else {
            $final = $attempts >= $max || $gone;
            $d->forceFill(['status' => $final ? 'failed' : 'retrying', 'attempts' => $attempts, 'last_status_code' => $status, 'last_error' => mb_substr($error ?? "The receiver answered HTTP {$status}.", 0, 300),
                'last_duration_ms' => $ms, 'next_attempt_at' => $final ? null : now()->addMinutes(self::BACKOFF[min($attempts, count(self::BACKOFF)) - 1])])->save();
            $e->forceFill(['last_failure_at' => now(), 'consecutive_failures' => $final ? $e->consecutive_failures + 1 : $e->consecutive_failures])->save();
            $this->maybeDisable($e, $gone);
        }
        $this->logger->write(null, 'outbound', 'webhook.delivery', $ok ? 'info' : 'warning', $ok ? 'Delivered.' : ($error ?? "HTTP {$status}"),
            ['endpoint' => $e->id, 'organization_id' => $e->organization_id, 'event' => $d->event_type, 'attempt' => $attempts, 'host' => parse_url($e->url, PHP_URL_HOST)], $status, $ms);

        return $d;
    }

    private function maybeDisable(WebhookEndpoint $e, bool $gone): void
    {
        $limit = max(3, SettingsRegistry::int('integrations', 'webhook_disable_after'));
        if ($e->enabled && ($gone || $e->consecutive_failures >= $limit)) {
            $e->forceFill(['enabled' => false, 'disabled_reason' => $gone ? 'The receiver answered 410 Gone.' : "Switched off after {$limit} failed deliveries in a row."])->save();
            $this->alerts->endpointDisabled($e);
        }
    }

    /** Sends every due delivery, oldest first. @return int attempted */
    public function deliverDue(int $batch = 50): int
    {
        $n = 0;
        WebhookDelivery::query()->with('endpoint')->whereIn('status', ['pending', 'retrying'])->where('next_attempt_at', '<=', now())->orderBy('next_attempt_at')->limit($batch)->get()
            ->each(function (WebhookDelivery $d) use (&$n) {
                if (! $d->endpoint->enabled) {
                    $d->forceFill(['status' => 'abandoned', 'next_attempt_at' => null, 'last_error' => 'The endpoint is switched off.'])->save();

                    return;
                }
                $this->attempt($d);
                $n++;
            });

        return $n;
    }
}

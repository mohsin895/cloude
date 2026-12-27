<?php

declare(strict_types=1);

namespace App\Modules\Marketing\Console;

use App\Modules\Integrations\Models\IntegrationConnection;
use App\Modules\Integrations\Services\IntegrationLogger;
use App\Modules\Management\Services\SettingsRegistry;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * GA4's Measurement Protocol is write-only, so a connection cannot be "tested" with a read call. This sends one sample purchase to Google's
 * DEBUG endpoint, which validates the measurement ID, API secret and payload shape and records nothing, and then marks the connection as tested.
 * What it proves: Google accepts the format and the secret/ID pair. What it does not prove: that events appear in reports, or that consent mode,
 * attribution or conversion marking in the GA4 property are set up.
 */
final class ValidateGa4Connection extends Command
{
    protected $signature = 'ads:validate-ga4 {connection : id of the GA4 connection}';

    protected $description = 'Validate a GA4 Measurement Protocol connection against the debug endpoint';

    public function handle(IntegrationLogger $log): int
    {
        $c = IntegrationConnection::query()->with('provider')->find($this->argument('connection'));
        $id = SettingsRegistry::get('tracking', 'ga4_id');
        if (! $c || $c->provider->slug !== 'ga4' || ! is_string($id) || $id === '') {
            $this->error('Not a GA4 connection, or the GA4 measurement ID setting is empty.');

            return self::FAILURE;
        }
        try {
            $r = Http::timeout(10)->asJson()->post('https://www.google-analytics.com/debug/mp/collect?'.http_build_query(['measurement_id' => $id, 'api_secret' => (string) ($c->credentials['api_secret'] ?? '')]), [
                'client_id' => 'validation.0000000001',
                'events' => [['name' => 'purchase', 'params' => ['transaction_id' => 'VALIDATION', 'currency' => 'USD', 'value' => 1.0, 'engagement_time_msec' => 1]]],
            ]);
        } catch (Throwable) {
            $this->error('Network error: Google could not be reached.');

            return self::FAILURE;
        }
        $messages = (array) ($r->json('validationMessages') ?? []);
        $ok = $r->successful() && $messages === [];
        $c->forceFill(['last_test_ok' => $ok, 'last_tested_at' => now(), 'status' => $ok ? 'healthy' : 'degraded'])->save();
        $log->write($c, 'outbound', 'connection.test', $ok ? 'info' : 'error', $ok ? 'GA4 debug validation passed.' : 'GA4 debug validation failed: '.mb_substr((string) ($messages[0]['description'] ?? 'HTTP '.$r->status()), 0, 200), [], $r->status());
        $this->{$ok ? 'info' : 'error'}($ok ? 'Validation passed (format and secret accepted by the debug endpoint).' : 'Validation failed: '.($messages[0]['description'] ?? 'HTTP '.$r->status()));

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}

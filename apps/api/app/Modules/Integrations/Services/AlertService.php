<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Services;

use App\Modules\Identity\Models\StaffUser;
use App\Modules\Integrations\Models\IntegrationAlert;
use App\Modules\Integrations\Models\IntegrationConnection;
use App\Modules\Integrations\Models\WebhookEndpoint;
use App\Modules\Integrations\Notifications\IntegrationAlertNotification;
use App\Modules\Management\Services\SettingsRegistry;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * Opens an alert when a connection goes down or degrades, resolves it when it recovers, and emails the people responsible once per
 * alert (not once per failed check). One open alert exists per cause: the database enforces it.
 */
final class AlertService
{
    public function __construct(private readonly IntegrationLogger $logger) {}

    public function evaluate(IntegrationConnection $c): void
    {
        $c->loadMissing('provider');
        $name = $c->provider->name.' · '.$c->label;
        if ($c->last_test_ok === true) {
            $this->resolve("down:{$c->id}");
            $this->resolve("degraded:{$c->id}");

            return;
        }
        if ($c->status === 'down') {
            $this->resolve("degraded:{$c->id}");
            $this->open("down:{$c->id}", 'connection_down', 'critical', "{$name} is down: {$c->consecutive_failures} checks in a row failed. Last message: {$c->last_test_message}", $c->id);
        } elseif ($c->status === 'degraded') {
            $this->open("degraded:{$c->id}", 'connection_degraded', 'warning', "{$name} failed its latest check. Last message: {$c->last_test_message}", $c->id);
        }
    }

    public function endpointDisabled(WebhookEndpoint $e): void
    {
        $this->open("webhook:{$e->id}", 'webhook_disabled', 'warning', 'Webhook endpoint '.parse_url($e->url, PHP_URL_HOST).' was switched off after repeated failed deliveries.', null, $e->id, notify: $e->organization_id === null);
    }

    public function open(string $key, string $kind, string $severity, string $message, ?string $connectionId, ?string $endpointId = null, bool $notify = true): ?IntegrationAlert
    {
        if (IntegrationAlert::query()->where('dedupe_key', $key)->where('status', '<>', 'resolved')->exists()) {
            return null;
        }
        $alert = IntegrationAlert::query()->create(['connection_id' => $connectionId, 'webhook_endpoint_id' => $endpointId, 'kind' => $kind, 'severity' => $severity, 'message' => mb_substr(SecretRedactor::text($message), 0, 400), 'status' => 'open', 'dedupe_key' => $key, 'opened_at' => now()]);
        if ($notify) {
            $this->notify($alert);
        }

        return $alert;
    }

    public function resolve(string $key): void
    {
        $alert = IntegrationAlert::query()->where('dedupe_key', $key)->where('status', '<>', 'resolved')->first();
        if ($alert) {
            $alert->forceFill(['status' => 'resolved', 'resolved_at' => now()])->save();
            $this->logger->write(null, 'system', 'alert.resolved', 'info', "Alert resolved: {$alert->kind}", ['alert' => $alert->id]);
        }
    }

    private function notify(IntegrationAlert $alert): void
    {
        try {
            $emails = collect(explode(',', (string) SettingsRegistry::get('integrations', 'alert_emails')))->map(fn ($e) => trim((string) $e))->filter(fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL))->values();
            if ($emails->isNotEmpty()) {
                Notification::route('mail', $emails->all())->notify(new IntegrationAlertNotification($alert));
            } else {
                $staff = StaffUser::query()->where('status', 'active')->get()->filter(fn (StaffUser $s) => $s->hasPermission('integrations.manage'));
                Notification::send($staff, new IntegrationAlertNotification($alert));
            }
            $alert->forceFill(['notified_at' => now()])->save();
        } catch (\Throwable $e) {
            Log::warning('integration alert not emailed: '.$e->getMessage());
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Services;

use App\Modules\Integrations\Models\WebhookDelivery;
use App\Modules\Integrations\Models\WebhookEndpoint;

/**
 * Turns one platform event into one delivery per subscribed endpoint. The event id comes from the outbox, and the
 * (endpoint, event) pair is unique, so a relayed-twice event never produces a duplicate delivery.
 */
final class WebhookDispatcher
{
    /** @param  array<string, mixed>  $data */
    public function publish(string $eventId, string $type, ?string $organizationId, array $data, ?string $onlyEndpoint = null): int
    {
        $n = 0;
        $endpoints = WebhookEndpoint::query()->where('enabled', true)
            ->when($onlyEndpoint, fn ($q) => $q->whereKey($onlyEndpoint))
            ->where(fn ($q) => $q->whereNull('organization_id')->when($organizationId, fn ($q2) => $q2->orWhere('organization_id', $organizationId)))->get();
        foreach ($endpoints as $e) {
            if (! WebhookEvents::matches($e->events, $type)) {
                continue;
            }
            $created = WebhookDelivery::query()->firstOrCreate(['endpoint_id' => $e->id, 'event_id' => $eventId], [
                'event_type' => $type, 'status' => 'pending', 'next_attempt_at' => now(),
                'payload' => ['id' => $eventId, 'type' => $type, 'api_version' => config('nelsis.integrations.event_api_version'), 'created_at' => now()->toIso8601String(), 'organization_id' => $organizationId, 'data' => SecretRedactor::array($data)],
            ]);
            $n += $created->wasRecentlyCreated ? 1 : 0;
        }

        return $n;
    }
}

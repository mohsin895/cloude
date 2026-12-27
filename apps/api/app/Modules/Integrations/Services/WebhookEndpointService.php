<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Services;

use App\Core\Exceptions\ApiException;
use App\Modules\Integrations\Models\WebhookDelivery;
use App\Modules\Integrations\Models\WebhookEndpoint;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** Endpoint lifecycle shared by the customer portal (organisation endpoints) and the staff console (platform endpoints). */
final class WebhookEndpointService
{
    private const MAX_PER_ORG = 20;

    public function __construct(private readonly WebhookDispatcher $dispatcher, private readonly WebhookSender $sender) {}

    /**
     * @param  array<string, mixed>  $data
     * @return array{endpoint: WebhookEndpoint, secret: string} the secret is shown once
     */
    public function create(?string $organizationId, array $data, Model $by): array
    {
        UrlGuard::check($data['url']);
        if ($organizationId !== null && WebhookEndpoint::query()->where('organization_id', $organizationId)->count() >= self::MAX_PER_ORG) {
            throw ApiException::make('webhook.limit', 'You can have up to '.self::MAX_PER_ORG.' webhook endpoints.', 409);
        }
        $secret = 'whsec_'.Str::random(40);
        $e = WebhookEndpoint::query()->create([
            'organization_id' => $organizationId, 'url' => $data['url'], 'description' => $data['description'] ?? null, 'secret' => $secret,
            'events' => WebhookEvents::validate($data['events']), 'enabled' => true, 'created_by_type' => $by->getMorphClass(), 'created_by_id' => (string) $by->getKey(),
        ]);

        return ['endpoint' => $e, 'secret' => $secret];
    }

    /** @param  array<string, mixed>  $data */
    public function update(WebhookEndpoint $e, array $data): WebhookEndpoint
    {
        if (isset($data['url'])) {
            UrlGuard::check($data['url']);
            $e->url = $data['url'];
        }
        if (array_key_exists('description', $data)) {
            $e->description = $data['description'];
        }
        if (isset($data['events'])) {
            $e->events = WebhookEvents::validate($data['events']);
        }
        if (isset($data['enabled'])) {
            $e->enabled = (bool) $data['enabled'];
            if ($e->enabled) {
                $e->disabled_reason = null;
                $e->consecutive_failures = 0;
            }
        }
        $e->save();

        return $e;
    }

    /** @return string the new secret, shown once */
    public function rotateSecret(WebhookEndpoint $e): string
    {
        $secret = 'whsec_'.Str::random(40);
        $e->forceFill(['secret' => $secret])->save();

        return $secret;
    }

    public function sendTest(WebhookEndpoint $e): WebhookDelivery
    {
        $id = 'evt_test_'.Str::lower(Str::random(20));
        $this->dispatcher->publish($id, 'webhook.test', $e->organization_id, ['message' => 'This is a test event from Nelsis Cloud.'], $e->id);
        $d = WebhookDelivery::query()->where(['endpoint_id' => $e->id, 'event_id' => $id])->first();
        if (! $d) {
            throw ApiException::make('webhook.test_not_subscribed', 'Subscribe this endpoint to “webhook.test” (or “*”) to receive test events.', 409);
        }

        return $this->sender->attempt($d);
    }

    public function retry(WebhookDelivery $d): WebhookDelivery
    {
        if (! in_array($d->status, ['failed', 'abandoned', 'retrying'], true)) {
            throw ApiException::make('webhook.not_retryable', 'Only failed deliveries can be retried.', 409);
        }
        $d->loadMissing('endpoint');
        if (! $d->endpoint->enabled) {
            throw ApiException::make('webhook.endpoint_disabled', 'Switch the endpoint back on first.', 409);
        }
        $d->forceFill(['status' => 'pending', 'next_attempt_at' => now(), 'attempts' => 0])->save();

        return $this->sender->attempt($d);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Hosting\Services;

use App\Core\Exceptions\ApiException;
use App\Modules\Hosting\Models\HostingAccount;
use App\Modules\Hosting\Models\HostingServer;
use App\Modules\Hosting\Models\HostingWebhookEvent;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Notifications from hook scripts installed on a panel server (cPanel standardized hooks, Plesk event
 * handlers, DirectAdmin custom scripts; examples in docs/hosting/hooks). Each request is signed:
 *
 *   X-Nelsis-Event-Id:  unique id (replays are ignored)
 *   X-Nelsis-Timestamp: unix seconds (rejected if more than 5 minutes off)
 *   X-Nelsis-Signature: hex HMAC-SHA256 of "<timestamp>.<raw body>" with the server's webhook secret
 *
 * A notification never changes an account directly: it queues a sync that reads the account from the
 * panel API and records what the panel says.
 */
final class HostingWebhooks
{
    public const TYPES = ['account.created', 'account.suspended', 'account.unsuspended', 'account.removed', 'account.package_changed', 'quota.warning', 'backup.completed'];

    public function __construct(private readonly HostingOperations $operations) {}

    public function receive(HostingServer $server, string $eventId, string $timestamp, string $signature, string $body): HostingWebhookEvent
    {
        if (! ctype_digit($timestamp) || abs(time() - (int) $timestamp) > (int) config('nelsis.hosting.webhook_tolerance', 300)) {
            throw ApiException::make('webhook.stale', 'The timestamp is missing or too old.', 401);
        }
        $expected = hash_hmac('sha256', $timestamp.'.'.$body, $server->webhook_secret);
        if (! hash_equals($expected, strtolower($signature))) {
            throw ApiException::make('webhook.signature', 'The signature does not match.', 401);
        }
        if (! preg_match('/^[A-Za-z0-9._:-]{8,120}$/', $eventId)) {
            throw ApiException::make('webhook.event_id', 'A unique event id is required.', 422);
        }
        $payload = json_decode($body, true);
        if (! is_array($payload) || ! in_array($payload['type'] ?? null, self::TYPES, true)) {
            throw ApiException::make('webhook.payload', 'Unknown event type.', 422);
        }
        $username = isset($payload['username']) && is_string($payload['username']) && preg_match('/^[a-z0-9_.-]{1,64}$/i', $payload['username']) ? strtolower($payload['username']) : null;

        try {
            // A savepoint, so a duplicate does not abort a surrounding transaction.
            $event = DB::transaction(fn () => HostingWebhookEvent::query()->create(['hosting_server_id' => $server->id, 'event_id' => $eventId,
                'type' => $payload['type'], 'username' => $username, 'payload' => $payload, 'status' => 'received', 'received_at' => now()]));
        } catch (UniqueConstraintViolationException) {
            return HostingWebhookEvent::query()->where(['hosting_server_id' => $server->id, 'event_id' => $eventId])->firstOrFail(); // replay: already handled
        }

        $account = $username ? HostingAccount::query()->where(['hosting_server_id' => $server->id, 'panel_username' => $username])->whereNotIn('status', ['terminated', 'failed'])->first() : null;
        if (! $account) {
            $event->forceFill(['status' => 'ignored', 'result' => 'No managed account with that username on this server.', 'processed_at' => now()])->save();

            return $event;
        }
        $op = $this->operations->enqueue($server, $account, 'sync', ['trigger' => 'webhook', 'event_id' => $event->id], [], "webhook:{$event->id}");
        $event->forceFill(['status' => 'processed', 'result' => "Queued a check of {$username} at the panel (operation {$op->id}).", 'processed_at' => now()])->save();

        return $event;
    }
}

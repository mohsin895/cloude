<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Http\Controllers;

use App\Modules\Integrations\Models\IntegrationConnection;
use App\Modules\Integrations\Services\IntegrationLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Generic inbound endpoint for a connection. It authenticates the sender by an unguessable path token and, when the sender signs
 * the raw body (HMAC-SHA256 in X-Nelsis-Signature, using the connection's inbound secret), proves the body is unchanged. It records
 * that an event arrived, never its body, and it triggers nothing on its own: provider-specific handling belongs in a native module.
 */
final class InboundWebhookController
{
    public function __construct(private readonly IntegrationLogger $logger) {}

    public function __invoke(Request $request, string $token): JsonResponse
    {
        $c = IntegrationConnection::query()->with('provider')->where('webhook_token', $token)->first();
        if (! $c || ! $c->enabled) {
            return response()->json(['type' => 'about:blank', 'title' => 'Not found', 'status' => 404, 'code' => 'integration.inbound_not_found'], 404);
        }
        $raw = $request->getContent();
        $given = (string) $request->header('X-Nelsis-Signature', '');
        $verified = false;
        if ($given !== '' && $c->webhook_secret) {
            $verified = hash_equals(hash_hmac('sha256', $raw, $c->webhook_secret), preg_replace('/^sha256=/', '', $given) ?? '');
        }
        if ($given !== '' && ! $verified) {
            $this->logger->write($c, 'inbound', 'webhook.rejected', 'warning', 'Signature did not match.', ['bytes' => strlen($raw)], 401);

            return response()->json(['type' => 'about:blank', 'title' => 'Invalid signature', 'status' => 401, 'code' => 'integration.inbound_signature'], 401);
        }
        $json = json_decode($raw, true);
        $name = is_array($json) ? (string) ($json['type'] ?? $json['event'] ?? $json['event_type'] ?? '') : '';
        $this->logger->write($c, 'inbound', 'webhook.received', $verified ? 'info' : 'warning', $verified ? 'Received a signed event.' : 'Received an unsigned event; nothing was acted on.',
            ['verified' => $verified, 'event' => mb_substr(preg_replace('/[^A-Za-z0-9._:-]/', '', $name) ?? '', 0, 60), 'bytes' => strlen($raw), 'content_type' => (string) $request->header('Content-Type')], 202);

        return response()->json(['received' => true, 'verified' => $verified], 202);
    }
}

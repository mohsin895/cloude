<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Http\Controllers;

use App\Core\Exceptions\ApiException;
use App\Modules\Notifications\Models\NotificationDelivery;
use App\Modules\Notifications\Models\WhatsappOptIn;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Meta's webhook: the subscription handshake (GET) and delivery statuses plus customer replies (POST).
 * Every POST must carry a valid X-Hub-Signature-256 made with the app secret; anything else is refused.
 * A customer who replies STOP is opted out at once.
 */
final class WhatsAppWebhookController
{
    public function verify(Request $request): Response
    {
        $token = (string) config('nelsis.notifications.whatsapp.verify_token');
        if ($token === '' || $request->query('hub_mode') !== 'subscribe' || ! hash_equals($token, (string) $request->query('hub_verify_token'))) {
            throw ApiException::make('whatsapp.forbidden', 'Verification failed.', 403);
        }

        return response((string) $request->query('hub_challenge'), 200, ['Content-Type' => 'text/plain']);
    }

    public function receive(Request $request): JsonResponse
    {
        $secret = (string) config('nelsis.notifications.whatsapp.app_secret');
        $expected = 'sha256='.hash_hmac('sha256', $request->getContent(), $secret);
        if ($secret === '' || ! hash_equals($expected, (string) $request->header('X-Hub-Signature-256'))) {
            throw ApiException::make('whatsapp.bad_signature', 'Invalid signature.', 401);
        }

        foreach ((array) $request->json('entry', []) as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $value = (array) ($change['value'] ?? []);
                foreach ((array) ($value['statuses'] ?? []) as $s) {
                    if (($s['status'] ?? null) === 'failed' && isset($s['id'])) {
                        NotificationDelivery::query()->where(['channel' => 'whatsapp', 'provider_ref' => $s['id']])
                            ->update(['status' => 'failed', 'error' => mb_substr('WhatsApp reported: '.json_encode($s['errors'][0]['title'] ?? 'failed'), 0, 500)]);
                    }
                }
                foreach ((array) ($value['messages'] ?? []) as $m) {
                    $text = strtoupper(trim((string) ($m['text']['body'] ?? '')));
                    if (in_array($text, ['STOP', 'UNSUBSCRIBE', 'CANCEL'], true) && isset($m['from'])) {
                        WhatsappOptIn::query()->where('phone', '+'.ltrim((string) $m['from'], '+'))->where('status', 'confirmed')->update(['status' => 'revoked', 'revoked_at' => now()]);
                    }
                }
            }
        }

        return response()->json(['received' => true]);
    }
}

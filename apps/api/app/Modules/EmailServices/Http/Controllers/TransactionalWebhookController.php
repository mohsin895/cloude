<?php

declare(strict_types=1);

namespace App\Modules\EmailServices\Http\Controllers;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\EmailServices\Transactional\TransactionalEvents;
use App\Modules\EmailServices\Transactional\TransactionalFactory;
use App\Modules\Providers\Models\ProviderAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Delivery events (delivered, bounced, spam complaint) from a transactional email provider. Postmark does not sign webhooks, so the URL
 * carries a long random secret (kept in the encrypted account credentials and compared in constant time). The payload is monitoring
 * data only: it updates message status and the suppression list, and can never activate or pay for anything. Unknown account and wrong
 * secret get the same answer.
 */
final class TransactionalWebhookController
{
    public function __invoke(Request $request, string $account, string $secret, TransactionalEvents $events): JsonResponse
    {
        $a = preg_match('/^[0-9a-z]{26}$/', $account) ? ProviderAccount::query()->with('provider')->where('status', 'active')->find($account) : null;
        $expected = (string) (((array) $a?->credentials)['webhook_secret'] ?? '');
        if (! $a || $a->provider?->type !== 'transactional_email' || ! TransactionalFactory::supports((string) $a->provider->adapter) || $expected === '' || ! hash_equals($expected, $secret)) {
            throw ApiException::make('webhook.unauthorized', 'Not found.', 404);
        }
        $payload = $request->json()->all();
        if ($payload === [] || strlen((string) $request->getContent()) > 200_000) {
            throw ApiException::make('webhook.invalid', 'Send a JSON event.', 422);
        }
        $status = $events->ingest($a, $payload, $request->header('X-PM-Webhook-Trace-Id') ?: null);

        return ApiResponse::accepted(['status' => $status]);
    }
}

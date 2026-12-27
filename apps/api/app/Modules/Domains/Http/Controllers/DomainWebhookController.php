<?php

declare(strict_types=1);

namespace App\Modules\Domains\Http\Controllers;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\Domains\Registrar\RegistrarFactory;
use App\Modules\Domains\Services\DomainOperations;
use App\Modules\Providers\Models\ProviderAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Registrar webhooks. DNSimple does not sign webhooks, so the URL carries a long random secret (kept in the encrypted account
 * credentials, compared in constant time) and the payload is treated as a HINT: it only names a domain, and the answer is always a
 * fresh authenticated read of that domain from the registrar (a sync operation). A forged or replayed event therefore cannot change
 * anything. Events are stored once (deduplicated) so staff can see what arrived.
 */
final class DomainWebhookController
{
    public function __invoke(Request $request, string $account, string $secret, DomainOperations $ops): JsonResponse
    {
        $a = preg_match('/^[0-9a-z]{26}$/', $account) ? ProviderAccount::query()->with('provider')->where('status', 'active')->find($account) : null;
        $expected = (string) (((array) $a?->credentials)['webhook_secret'] ?? '');
        // same answer for an unknown account and a wrong secret
        if (! $a || $a->provider?->type !== 'registrar' || $expected === '' || ! hash_equals($expected, $secret)) {
            throw ApiException::make('webhook.unauthorized', 'Not found.', 404);
        }
        $payload = $request->json()->all();
        if ($payload === [] || strlen((string) $request->getContent()) > 200_000) {
            throw ApiException::make('webhook.invalid', 'Send a JSON event.', 422);
        }
        try {
            $hint = RegistrarFactory::for($a)->parseWebhook($payload);
        } catch (Throwable) {
            $hint = null;
        }
        $key = $hint['id'] ?? hash('sha256', (string) $request->getContent());
        $id = strtolower((string) Str::ulid());
        $inserted = DB::table('domain_webhook_events')->insertOrIgnore(['id' => $id, 'provider_account_id' => $a->id, 'dedupe_key' => Str::limit($key, 150, ''), 'event' => $hint['event'] ?? null, 'fqdn' => $hint['fqdn'] ?? null,
            'payload' => json_encode($this->scrub($payload)), 'status' => 'received', 'created_at' => now(), 'updated_at' => now()]);
        if (! $inserted) {
            return ApiResponse::accepted(['duplicate' => true]);
        }
        $note = null;
        $status = 'ignored';
        $domain = ($hint['fqdn'] ?? null) ? DB::table('domains')->where(['fqdn' => $hint['fqdn'], 'registrar_account_id' => $a->id])->first() : null;
        if (! $hint) {
            $note = 'Unrecognised payload.';
        } elseif (! $domain) {
            $note = 'No domain of ours at this registrar account matches.';
        } else {
            try {
                $ops->enqueue($domain, 'sync', [], 'sync:'.$domain->id.':hook:'.substr(hash('sha256', $key), 0, 20));
                $status = 'processed';
            } catch (ApiException $e) {
                $status = 'failed';
                $note = $e->getMessage();
            }
        }
        DB::table('domain_webhook_events')->where('id', $id)->update(['status' => $status, 'note' => $note, 'processed_at' => now(), 'updated_at' => now()]);

        return ApiResponse::accepted(['received' => true]);
    }

    /** @param array<array-key, mixed> $p @return array<array-key, mixed> keeps the event, drops anything credential-like */
    private function scrub(array $p): array
    {
        foreach ($p as $k => $v) {
            if (is_string($k) && preg_match('/pass|token|secret|auth_code|key/i', $k)) {
                $p[$k] = '[redacted]';
            } elseif (is_array($v)) {
                $p[$k] = $this->scrub($v);
            }
        }

        return $p;
    }
}

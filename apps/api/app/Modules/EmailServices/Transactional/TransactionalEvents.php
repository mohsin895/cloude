<?php

declare(strict_types=1);

namespace App\Modules\EmailServices\Transactional;

use App\Modules\Providers\Models\ProviderAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Provider events for platform email (delivered, bounced, complaint). They are monitoring data and drive the suppression list.
 * They never activate anything or prove a payment, and a forged one can at worst suppress an address, which staff can lift.
 */
final class TransactionalEvents
{
    /** @param array<array-key, mixed> $payload @return 'processed'|'ignored'|'duplicate' */
    public function ingest(ProviderAccount $account, array $payload, ?string $traceId = null): string
    {
        $e = TransactionalFactory::for($account)->parseWebhook($payload);
        if ($e === null) {
            return 'ignored';
        }
        $key = Str::limit($traceId ? $traceId.':'.$e['id'] : $e['id'], 150, '');
        $inserted = DB::table('transactional_events')->insertOrIgnore(['id' => strtolower((string) Str::ulid()), 'provider_account_id' => $account->id, 'dedupe_key' => $key, 'event' => $e['event'], 'recipient' => $e['recipient'],
            'provider_message_id' => $e['message_id'], 'detail' => $e['detail'], 'hard' => $e['hard'], 'payload' => json_encode($this->scrub($payload)), 'status' => 'processed',
            'occurred_at' => $e['occurred_at'] ? date('c', (int) strtotime($e['occurred_at'])) : now(), 'created_at' => now(), 'updated_at' => now()]);
        if (! $inserted) {
            return 'duplicate';
        }
        if ($e['message_id']) {
            $status = ['delivered' => 'delivered', 'bounced' => 'bounced', 'complaint' => 'complaint'][$e['event']] ?? null;
            if ($status) {
                // a late "delivered" never overwrites a bounce
                DB::table('transactional_messages')->where(['provider_account_id' => $account->id, 'provider_message_id' => $e['message_id']])
                    ->when($status === 'delivered', fn ($q) => $q->whereIn('status', ['accepted', 'queued']))
                    ->update(['status' => $status, 'detail' => $e['detail'], 'delivered_at' => $status === 'delivered' ? now() : null, 'updated_at' => now()]);
            }
        }
        if ($e['hard'] && $e['recipient'] && in_array($e['event'], ['bounced', 'complaint'], true)) {
            SuppressionList::add($e['recipient'], $e['event'] === 'complaint' ? 'complaint' : 'bounce', $account->id, $e['detail']);
        }

        return 'processed';
    }

    /** @param array<array-key, mixed> $p @return array<array-key, mixed> */
    private function scrub(array $p): array
    {
        foreach ($p as $k => $v) {
            if (is_string($k) && preg_match('/pass|token|secret|auth|key|content|body/i', $k)) {
                $p[$k] = '[redacted]';
            } elseif (is_array($v)) {
                $p[$k] = $this->scrub($v);
            }
        }

        return $p;
    }
}

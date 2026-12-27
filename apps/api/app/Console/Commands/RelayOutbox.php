<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Core\Outbox\OutboxEvent;
use App\Core\Outbox\OutboxEventPublished;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Publishes committed outbox events as Laravel events (listeners are usually queued). Rows are claimed
 * with SKIP LOCKED so several relays can run safely. Delivery is at-least-once: listeners must be
 * idempotent (they receive the outbox event id).
 */
final class RelayOutbox extends Command
{
    protected $signature = 'outbox:relay {--batch=100}';

    protected $description = 'Publish pending transactional outbox events';

    public function handle(): int
    {
        $published = 0;
        DB::transaction(function () use (&$published) {
            $rows = OutboxEvent::query()->whereNull('published_at')->where('available_at', '<=', now())
                ->orderBy('available_at')->limit((int) $this->option('batch'))->lock('FOR UPDATE SKIP LOCKED')->get();
            foreach ($rows as $row) {
                try {
                    event(new OutboxEventPublished($row->id, $row->type, $row->aggregate_type, $row->aggregate_id, $row->payload));
                    $row->forceFill(['published_at' => now()])->save();
                    $published++;
                } catch (\Throwable $e) {
                    $row->forceFill(['attempts' => $row->attempts + 1, 'last_error' => mb_substr($e->getMessage(), 0, 2000),
                        'available_at' => now()->addSeconds(min(3600, 2 ** min($row->attempts + 1, 12)))])->save();
                }
            }
        });
        $this->line("published {$published}");

        return self::SUCCESS;
    }
}

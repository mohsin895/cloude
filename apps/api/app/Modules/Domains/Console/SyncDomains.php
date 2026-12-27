<?php

declare(strict_types=1);

namespace App\Modules\Domains\Console;

use App\Core\Exceptions\ApiException;
use App\Modules\Domains\Services\DomainOperations;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Queues a registrar read-back for domains that have not been synced for a while, and for domains past their expiry (the registrar,
 * not the calendar, decides whether one has expired or was renewed). Webhooks add to this; they never replace it.
 */
final class SyncDomains extends Command
{
    protected $signature = 'nelsis:domains:sync {--limit=100}';

    protected $description = 'Queue registrar syncs for stale and overdue domains';

    public function handle(DomainOperations $ops): int
    {
        $stale = now()->subHours((int) config('nelsis.domains.sync_stale_hours', 24));
        $domains = DB::table('domains')->whereNotNull('registrar_account_id')->whereIn('status', ['active', 'expiring', 'expired', 'redemption'])
            ->where(fn ($q) => $q->whereNull('registrar_synced_at')->orWhere('registrar_synced_at', '<', $stale)->orWhere(fn ($w) => $w->where('expires_at', '<', now())->where('registrar_synced_at', '<', now()->subHour())))
            ->orderByRaw('registrar_synced_at NULLS FIRST')->limit((int) $this->option('limit'))->get();
        $n = 0;
        foreach ($domains as $d) {
            try {
                $ops->enqueue($d, 'sync', [], 'sync:'.$d->id.':'.now()->format('YmdH'));
                $n++;
            } catch (ApiException) {
                // not managed by an automated registrar
            }
        }
        // Pending transfers are polled by their own operation; make sure none was left without one.
        $this->info("Queued {$n} syncs.");

        return self::SUCCESS;
    }
}

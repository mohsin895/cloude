<?php

declare(strict_types=1);

namespace App\Modules\Hosting\Console;

use App\Modules\Hosting\Models\HostingAccount;
use App\Modules\Hosting\Models\HostingServer;
use App\Modules\Hosting\Services\HostingOperations;
use App\Modules\Hosting\Services\HostingReader;
use Illuminate\Console\Command;

/** Hourly: queue a usage/status refresh for every managed account on servers that report usage. */
final class SyncHosting extends Command
{
    protected $signature = 'nelsis:hosting:sync';

    protected $description = 'Queue usage and status refreshes for hosting accounts from their control panels';

    public function handle(HostingOperations $ops): int
    {
        $n = 0;
        foreach (HostingServer::query()->where('status', 'active')->get() as $server) {
            if (! (HostingReader::capabilities($server)['usage'] ?? false)) {
                continue;
            }
            HostingAccount::query()->where('hosting_server_id', $server->id)->whereIn('status', ['active', 'suspended'])->select(['id'])->chunkById(200, function ($rows) use ($ops, $server, &$n) {
                foreach ($rows as $a) {
                    $ops->enqueue($server, HostingAccount::query()->find($a->id), 'sync', ['trigger' => 'schedule'], [], "sync:{$a->id}:".now()->utc()->format('YmdH'), null, 2);
                    $n++;
                }
            });
        }
        $this->info("Queued {$n} refreshes.");

        return self::SUCCESS;
    }
}

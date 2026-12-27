<?php

declare(strict_types=1);

namespace App\Modules\Support\Console;

use App\Modules\Support\Services\AttachmentVault;
use App\Modules\Support\Services\ChatService;
use App\Modules\Support\Services\SlaMonitor;
use Illuminate\Console\Command;

final class SupportSweep extends Command
{
    protected $signature = 'nelsis:support:sweep';

    protected $description = 'SLA breaches and escalation, auto-closing, chat routing/timeouts, pending attachment scans';

    public function handle(SlaMonitor $sla, ChatService $chat, AttachmentVault $vault): int
    {
        $this->line('sla '.json_encode($sla->run()));
        $this->line('chat '.json_encode($chat->sweep()));
        $this->line('scans '.$vault->scanPending());

        return self::SUCCESS;
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Console;

use App\Modules\Integrations\Services\WebhookSender;
use Illuminate\Console\Command;

final class DeliverWebhooks extends Command
{
    protected $signature = 'nelsis:webhooks:deliver {--batch=50}';

    protected $description = 'Send due webhook deliveries (first attempts and retries)';

    public function handle(WebhookSender $sender): int
    {
        $this->line('attempted '.$sender->deliverDue((int) $this->option('batch')));

        return self::SUCCESS;
    }
}

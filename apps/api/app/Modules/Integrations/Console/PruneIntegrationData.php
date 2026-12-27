<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Console;

use App\Modules\Integrations\Models\ApiRequestLog;
use App\Modules\Integrations\Models\OauthAuthorizationCode;
use App\Modules\Integrations\Models\OauthRefreshToken;
use App\Modules\Integrations\Models\WebhookDelivery;
use App\Modules\Integrations\Services\HealthMonitor;
use App\Modules\Management\Services\SettingsRegistry;
use Illuminate\Console\Command;

final class PruneIntegrationData extends Command
{
    protected $signature = 'nelsis:integrations:prune';

    protected $description = 'Delete old integration logs, API request logs, finished webhook deliveries and expired OAuth codes';

    public function handle(HealthMonitor $monitor): int
    {
        $logs = $monitor->prune();
        $api = ApiRequestLog::query()->where('created_at', '<', now()->subDays(max(1, SettingsRegistry::int('integrations', 'api_log_retention_days'))))->delete();
        $deliveries = WebhookDelivery::query()->whereIn('status', ['delivered', 'failed', 'abandoned'])->where('updated_at', '<', now()->subDays(30))->delete();
        $codes = OauthAuthorizationCode::query()->where('expires_at', '<', now()->subDay())->delete() + OauthRefreshToken::query()->where('expires_at', '<', now()->subDays(7))->delete();
        $this->line("pruned logs={$logs} api={$api} deliveries={$deliveries} oauth={$codes}");

        return self::SUCCESS;
    }
}

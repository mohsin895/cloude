<?php

declare(strict_types=1);

namespace App\Modules\Hosting\Services;

use App\Core\Exceptions\ApiException;
use App\Core\Support\Time\TimePresenter;
use App\Modules\Hosting\Models\HostingAccount;
use App\Modules\Hosting\Models\HostingOperation;
use App\Modules\Hosting\Models\HostingServer;
use App\Modules\Hosting\Panels\PanelAdapter;
use App\Modules\Hosting\Panels\PanelException;
use App\Modules\Hosting\Panels\PanelFactory;
use App\Modules\Hosting\Panels\PanelHttp;
use Illuminate\Support\Facades\DB;

/** Read models for hosting accounts and operations (customer-safe unless $staff). */
final class HostingReader
{
    public const ACTION_LABEL = [
        'create' => 'Create account', 'suspend' => 'Suspend', 'unsuspend' => 'Reactivate', 'terminate' => 'Terminate', 'change_package' => 'Change package',
        'set_limits' => 'Change limits', 'password' => 'Change password', 'sync' => 'Refresh from panel', 'db_create' => 'Create database', 'db_delete' => 'Delete database',
        'ftp_create' => 'Create FTP account', 'ftp_delete' => 'Delete FTP account', 'dns_add' => 'Add DNS record', 'dns_delete' => 'Delete DNS record',
        'ssl_install' => 'Install certificate', 'autossl' => 'Run automatic SSL', 'backup_create' => 'Create backup', 'migrate_create' => 'Create on new server',
    ];

    public function __construct(private readonly TimePresenter $time) {}

    /** @return array<string, bool> */
    public static function capabilities(?HostingServer $server): array
    {
        return $server ? PanelFactory::for($server)->capabilities() : array_fill_keys(PanelAdapter::FEATURES, false);
    }

    /** @return array<string, mixed> */
    public function account(HostingAccount $a, bool $staff = false): array
    {
        $server = $a->hosting_server_id ? HostingServer::query()->find($a->hosting_server_id) : null;
        $caps = $a->managed() && in_array($a->status, ['active', 'suspended'], true) ? self::capabilities($server) : array_fill_keys(PanelAdapter::FEATURES, false);
        $panelUrl = $server ? match ($server->panel) {
            'cpanel' => 'https://'.$server->hostname.':2083', 'plesk' => 'https://'.$server->hostname.':8443', default => 'https://'.$server->hostname.':2222',
        } : null;
        $usage = (array) ($a->usage ?? []);

        return [
            'id' => $a->id, 'service_id' => $a->service_id, 'status' => $a->status, 'panel' => $a->panel, 'managed' => $a->managed(),
            'username' => $a->panel_username, 'primary_domain' => $a->primary_domain, 'package' => $a->package_ref, 'is_reseller' => $a->is_reseller,
            'status_message' => $staff ? $a->status_message : ($a->status_message ? self::customerMessage($a) : null),
            'server' => $server ? ['name' => $server->name, 'hostname' => $server->hostname, 'ip' => $server->shared_ip, 'nameservers' => $server->nameservers ?? [],
                'panel_url' => $panelUrl] + ($staff ? ['id' => $server->id, 'status' => $server->status] : []) : null,
            'limits' => $a->limits ?? array_filter(['disk_mb' => $a->disk_limit_mb, 'bandwidth_mb' => $a->bandwidth_limit_mb], fn ($v) => $v !== null),
            'usage' => $usage ?: null, 'usage_synced_at' => $a->usage_synced_at ? $this->time->iso($a->usage_synced_at) : null,
            'panel_confirmed_at' => $a->panel_confirmed_at ? $this->time->iso($a->panel_confirmed_at) : null,
            'capabilities' => $caps,
            'pending_operations' => HostingOperation::query()->where('hosting_account_id', $a->id)->whereIn('status', ['queued', 'running', 'retrying'])->count(),
            'sub_accounts' => $a->is_reseller ? HostingAccount::query()->where('parent_account_id', $a->id)->whereNot('status', 'terminated')->count() : null,
        ];
    }

    /** @return array<string, mixed> */
    public function operation(HostingOperation $op, bool $staff = false): array
    {
        $out = ['id' => $op->id, 'action' => $op->action, 'label' => self::ACTION_LABEL[$op->action] ?? $op->action, 'status' => $op->status, 'attempts' => $op->attempts,
            'summary' => self::summary($op), 'created_at' => $this->time->iso($op->created_at), 'finished_at' => $op->finished_at ? $this->time->iso($op->finished_at) : null,
            'next_attempt_at' => $op->next_attempt_at ? $this->time->iso($op->next_attempt_at) : null,
            'error' => $op->error ? ($staff || $op->error_kind === 'permanent' ? $op->error : 'The control panel could not be reached. We will keep trying and our team has been notified.') : null];
        if ($staff) {
            $out += ['error_kind' => $op->error_kind, 'max_attempts' => $op->max_attempts, 'params' => PanelHttp::redact((array) $op->params),
                'result' => $op->result, 'hosting_account_id' => $op->hosting_account_id, 'hosting_server_id' => $op->hosting_server_id,
                'server' => DB::table('hosting_servers')->where('id', $op->hosting_server_id)->value('name'), 'requested_by' => $op->requested_by_type];
        }

        return $out;
    }

    /**
     * Runs a live read at the panel and turns failures into a clear API error.
     *
     * @template T
     *
     * @param  callable(): T  $read
     * @return T
     */
    public static function live(callable $read): mixed
    {
        try {
            return $read();
        } catch (PanelException $e) {
            throw ApiException::make('hosting.panel_unavailable', $e->kind === 'permanent'
                ? $e->getMessage() : 'The control panel did not answer. Try again in a few minutes.', $e->kind === 'permanent' ? 409 : 502);
        }
    }

    private static function summary(HostingOperation $op): ?string
    {
        $p = (array) $op->params;

        return match ($op->action) {
            'db_create', 'db_delete' => $p['name'] ?? null,
            'ftp_create', 'ftp_delete' => $p['login'] ?? null,
            'dns_add', 'dns_delete' => isset($p['record']) ? trim(($p['record']['type'] ?? '').' '.($p['record']['name'] ?? '').' → '.($p['record']['value'] ?? '')) : null,
            'ssl_install' => $p['domain'] ?? null,
            'change_package' => $p['package'] ?? null,
            'create' => isset($p['username']) ? "{$p['username']} · {$p['domain']}" : null,
            default => null,
        };
    }

    private static function customerMessage(HostingAccount $a): string
    {
        return match ($a->status) {
            'failed' => 'The hosting account could not be set up on the control panel. Our team has been notified and will contact you.',
            default => 'Our team is looking into a problem with this account on the control panel.',
        };
    }
}

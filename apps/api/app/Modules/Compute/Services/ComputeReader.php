<?php

declare(strict_types=1);

namespace App\Modules\Compute\Services;

use App\Core\Support\Time\TimePresenter;
use App\Modules\Compute\Models\ComputeOperation;
use App\Modules\Compute\Providers\ComputeFactory;
use App\Modules\Hosting\Panels\PanelHttp;
use App\Modules\Providers\Models\ProviderAccount;
use App\Modules\Servers\Models\Server;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** How servers and operations look in API responses. Nothing here carries credentials, provider ids or raw provider errors for customers. */
final class ComputeReader
{
    public const ACTION_LABEL = ['create' => 'Create server', 'start' => 'Start', 'stop' => 'Shut down', 'force_stop' => 'Power off', 'reboot' => 'Reboot', 'hard_reboot' => 'Hard reset',
        'reinstall' => 'Reinstall', 'rescue_on' => 'Enable rescue mode', 'rescue_off' => 'Leave rescue mode', 'resize' => 'Resize', 'snapshot_create' => 'Create snapshot',
        'snapshot_delete' => 'Delete snapshot', 'snapshot_restore' => 'Restore snapshot', 'backup_create' => 'Create backup', 'backup_delete' => 'Delete backup', 'backup_restore' => 'Restore backup',
        'auto_backup_on' => 'Enable automatic backups', 'auto_backup_off' => 'Disable automatic backups', 'firewall' => 'Update firewall', 'rdns' => 'Update reverse DNS',
        'suspend' => 'Suspend', 'unsuspend' => 'Reinstate', 'terminate' => 'Terminate', 'gpu_attach' => 'Attach GPU', 'gpu_detach' => 'Detach GPU'];

    public function __construct(private readonly TimePresenter $time) {}

    /** @return array<string, bool> */
    public static function caps(Server $s): array
    {
        $a = $s->provider_account_id ? ProviderAccount::query()->with('provider')->find($s->provider_account_id) : null;

        return $a && $s->managed ? ComputeFactory::for($a)->capabilities() : [];
    }

    /** Actions this person could start right now: supported by the provider, allowed in the server's state, and not blocked by another operation. */
    /** @return list<string> */
    public static function actions(Server $s, bool $customer): array
    {
        if (! $s->managed || DB::table('compute_operations')->where('server_id', $s->id)->whereIn('status', ['queued', 'running', 'waiting', 'retrying'])->exists()) {
            return [];
        }
        $caps = self::caps($s);
        $out = [];
        foreach ($customer ? ComputeRules::CUSTOMER : array_keys(ComputeRules::FEATURE) as $action) {
            if (! ($caps[ComputeRules::FEATURE[$action]] ?? false)) {
                continue;
            }
            try {
                ComputeRules::assertCan($s, $action);
            } catch (\Throwable) {
                continue;
            }
            $out[] = $action;
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function server(Server $s, bool $staff = false): array
    {
        $ips = DB::table('server_ip_addresses')->where('server_id', $s->id)->orderByDesc('is_primary')->orderBy('version')->get(['address', 'version', 'is_primary', 'rdns']);
        $tpl = $s->os_template_id ? DB::table('os_templates')->where('id', $s->os_template_id)->first(['name', 'family', 'kind', 'driver_version', 'cuda_version']) : null;
        $gpu = DB::table('gpu_allocations as a')->join('gpu_models as m', 'm.id', '=', 'a.gpu_model_id')->where('a.server_id', $s->id)->get(['m.name', 'm.vendor', 'm.memory_gb', 'a.count']);
        $open = DB::table('compute_operations')->where('server_id', $s->id)->whereIn('status', ['queued', 'running', 'waiting', 'retrying'])->orderByDesc('created_at')->first(['id', 'action', 'status']);
        $caps = self::caps($s);
        $traffic = (array) (($s->provider_info ?? [])['traffic'] ?? []);
        $out = [
            'id' => $s->id, 'service_id' => $s->service_id, 'hostname' => $s->hostname, 'kind' => $s->kind, 'status' => $s->status, 'status_message' => $s->status_message, 'managed' => $s->managed,
            'power_state' => $s->power_state, 'vcpu' => $s->vcpu, 'ram_mb' => $s->ram_mb, 'disk_gb' => $s->disk_gb, 'bandwidth_limit_gb' => $s->bandwidth_limit_gb,
            'os' => $tpl ? ['name' => $tpl->name, 'family' => $tpl->family, 'kind' => $tpl->kind] : null,
            'ip_addresses' => $ips->map(fn ($i) => ['address' => $i->address, 'version' => (int) $i->version, 'primary' => (bool) $i->is_primary, 'rdns' => $i->rdns])->all(),
            'gpu' => $gpu->map(fn ($g) => ['model' => $g->name, 'vendor' => $g->vendor, 'vram_gb' => (int) $g->memory_gb, 'count' => (int) $g->count])->all(),
            'gpu_driver' => $tpl && $tpl->kind === 'gpu_driver' ? ['driver' => $tpl->driver_version, 'cuda' => $tpl->cuda_version] : null,
            'actions' => self::actions($s, ! $staff), 'features' => array_keys(array_filter($caps)), 'console_available' => (bool) ($caps['console'] ?? false) && $s->status === 'active',
            'root_password_pending' => app(ComputeSecrets::class)->pending($s), 'open_operation' => $open ? ['id' => $open->id, 'action' => $open->action, 'label' => self::ACTION_LABEL[$open->action] ?? $open->action, 'status' => $open->status] : null,
            'agent' => ['connected' => $s->agent_seen_at !== null && $s->agent_seen_at->gt(now()->subSeconds((int) config('nelsis.compute.agent_tolerance', 300))), 'last_seen_at' => $s->agent_seen_at ? $this->time->iso($s->agent_seen_at) : null, 'enabled' => $s->agent_token_hash !== null],
            'bandwidth' => ['limit_gb' => $s->bandwidth_limit_gb, 'month' => $traffic['month'] ?? null, 'in_bytes' => $traffic['in'] ?? null, 'out_bytes' => $traffic['out'] ?? null],
            'synced_at' => $s->power_synced_at ? $this->time->iso($s->power_synced_at) : null, 'created_at' => $this->time->iso($s->created_at),
        ];
        if ($staff) {
            $out += ['organization_id' => $s->organization_id, 'provider_account_id' => $s->provider_account_id, 'provider_ref' => $s->provider_ref, 'provider_node' => $s->provider_node,
                'compute_profile_id' => $s->compute_profile_id, 'confirmed_at' => $s->confirmed_at ? $this->time->iso($s->confirmed_at) : null];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function operation(ComputeOperation $op, bool $staff = false): array
    {
        $out = ['id' => $op->id, 'server_id' => $op->server_id, 'action' => $op->action, 'label' => self::ACTION_LABEL[$op->action] ?? $op->action, 'status' => $op->status, 'attempts' => $op->attempts,
            'created_at' => $this->time->iso($op->created_at), 'finished_at' => $op->finished_at ? $this->time->iso($op->finished_at) : null,
            'next_attempt_at' => $op->next_attempt_at ? $this->time->iso($op->next_attempt_at) : null,
            'error' => $op->error ? ($staff || $op->error_kind === 'permanent' ? $op->error : 'The provider could not complete this yet. We will keep trying and our team has been notified.') : null];
        if ($staff) {
            $result = (array) $op->result;
            unset($result['_run']);
            $out += ['stage' => $op->stage, 'polls' => $op->polls, 'max_attempts' => $op->max_attempts, 'error_kind' => $op->error_kind, 'params' => PanelHttp::redact((array) $op->params), 'result' => $result,
                'provider_account_id' => $op->provider_account_id, 'requested_by' => $op->requested_by_type, 'request_ip' => $op->request_ip, 'deadline_at' => $op->deadline_at ? $this->time->iso($op->deadline_at) : null];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function event(object $e, bool $staff = false): array
    {
        $out = ['id' => $e->id, 'type' => $e->type, 'from' => $e->from_status, 'to' => $e->to_status, 'at' => $this->time->iso(CarbonImmutable::parse((string) $e->created_at)),
            'actor' => $e->actor_type === 'staff_users' ? 'Nelsis staff' : ($e->actor_type === 'users' ? 'You or a team member' : 'System')];
        if ($staff) {
            $out += ['operation_id' => $e->compute_operation_id, 'actor_id' => $e->actor_id, 'ip' => $e->ip, 'detail' => $e->detail ? json_decode((string) $e->detail, true) : null];
        }

        return $out;
    }
}

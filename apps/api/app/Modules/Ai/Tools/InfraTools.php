<?php

declare(strict_types=1);

namespace App\Modules\Ai\Tools;

use App\Modules\Ai\Services\Analytics\AnomalyDetector;
use App\Modules\Ai\Services\Analytics\ResourceForecaster;
use Illuminate\Support\Facades\DB;

/** Read-only infrastructure analysis plus one proposal tool. The proposal can only ever become a validated platform operation after human approval. */
final class InfraTools
{
    /** @return list<AiTool> */
    public static function all(): array
    {
        $sid = ['type' => 'string', 'description' => 'Server id'];

        return [
            new AiTool('detect_anomalies', 'Statistical anomaly detection on one server\'s monitoring samples (CPU, memory, disk). Returns what was found, how much data it rests on, or that there is too little data.', ['admin', 'infra'],
                ['type' => 'object', 'properties' => ['server_id' => $sid, 'recent_hours' => ['type' => 'integer']], 'required' => ['server_id']], ['server_id' => ['required', 'regex:/^[0-9a-z]{26}$/'], 'recent_hours' => ['sometimes', 'integer', 'min:1', 'max:48']],
                fn (array $a) => app(AnomalyDetector::class)->forServer($a['server_id'], (int) ($a['recent_hours'] ?? 6)), 'services.view'),

            new AiTool('forecast_resources', 'Linear-trend forecast of disk, memory or CPU for one server, with fit quality, days until the usage limit and a refusal when the data does not support a forecast.', ['admin', 'infra'],
                ['type' => 'object', 'properties' => ['server_id' => $sid, 'metric' => ['type' => 'string', 'enum' => ['disk', 'memory', 'cpu']], 'horizon_days' => ['type' => 'integer']], 'required' => ['server_id', 'metric']],
                ['server_id' => ['required', 'regex:/^[0-9a-z]{26}$/'], 'metric' => ['required', 'in:disk,memory,cpu'], 'horizon_days' => ['sometimes', 'integer', 'min:1', 'max:90']],
                fn (array $a) => app(ResourceForecaster::class)->forecast($a['server_id'], $a['metric'], (int) ($a['horizon_days'] ?? 30)), 'services.view'),

            new AiTool('performance_insights', 'Percentile usage summary and right-sizing signal for one server.', ['admin', 'infra'],
                ['type' => 'object', 'properties' => ['server_id' => $sid, 'days' => ['type' => 'integer']], 'required' => ['server_id']], ['server_id' => ['required', 'regex:/^[0-9a-z]{26}$/'], 'days' => ['sometimes', 'integer', 'min:1', 'max:30']],
                function (array $a): array {
                    $s = DB::table('servers')->where('id', $a['server_id'])->first(['hostname', 'vcpu', 'ram_mb', 'disk_gb', 'status', 'kind']) ?? abort(404);

                    return ['server' => (array) $s] + UsageStats::summary($a['server_id'], (int) ($a['days'] ?? 7), (int) $s->disk_gb);
                }, 'services.view'),

            new AiTool('capacity_report', 'Fleet capacity: servers by status and kind per provider account, allocated vCPU/RAM/disk, and the servers closest to their limits (p95, last 7 days). Recommendations are rule-based.', ['admin', 'infra'],
                ['type' => 'object', 'properties' => new \stdClass], [],
                function (): array {
                    $fleet = DB::table('servers as s')->leftJoin('provider_accounts as pa', 'pa.id', '=', 's.provider_account_id')->where('s.status', 'active')->groupBy('pa.label', 's.kind')
                        ->selectRaw('coalesce(pa.label, \'manual\') as provider_account, s.kind, count(*) as servers, sum(s.vcpu) as vcpu, sum(s.ram_mb)/1024.0 as ram_gb, sum(s.disk_gb) as disk_gb')->get();
                    $hot = DB::table('compute_usage_samples as u')->join('servers as s', 's.id', '=', 'u.server_id')->where('s.status', 'active')->where('u.sampled_at', '>=', now()->subDays(7))->groupBy('s.id', 's.hostname', 's.disk_gb')
                        ->havingRaw('count(u.id) >= 24')->selectRaw('s.id, s.hostname, s.disk_gb, percentile_cont(0.95) within group (order by u.cpu_pct) as cpu_p95, percentile_cont(0.95) within group (order by 100.0*u.mem_used_mb/nullif(u.mem_total_mb,0)) as mem_p95, max(u.disk_used_gb) as disk_max')->get();
                    $recs = [];
                    foreach ($hot as $h) {
                        $disk = $h->disk_gb > 0 ? 100 * (float) $h->disk_max / $h->disk_gb : 0;
                        if ((float) $h->cpu_p95 >= 85 || (float) $h->mem_p95 >= 90 || $disk >= 90) {
                            $recs[] = ['server_id' => $h->id, 'hostname' => $h->hostname, 'cpu_p95' => round((float) $h->cpu_p95, 1), 'memory_p95' => round((float) $h->mem_p95, 1), 'disk_pct' => round($disk, 1), 'recommendation' => 'Near a limit: review for an upgrade or cleanup.'];
                        }
                    }

                    return ['fleet' => $fleet->map(fn ($f) => ['provider_account' => $f->provider_account, 'kind' => $f->kind, 'servers' => (int) $f->servers, 'vcpu' => (int) $f->vcpu, 'ram_gb' => round((float) $f->ram_gb, 1), 'disk_gb' => (int) $f->disk_gb])->all(),
                        'servers_with_enough_samples' => $hot->count(), 'near_limits' => array_slice($recs, 0, 15), 'rule' => 'Flags p95 CPU >= 85%, memory >= 90% or disk >= 90% over 7 days. Provider-side capacity is not visible to the platform.'];
                }, 'services.view'),

            new AiTool('propose_server_reboot', 'Propose a graceful reboot of one customer server. This is only a proposal; it runs only if an authorised staff member approves it AND the execution policy for reboots is switched on. It runs the platform\'s own validated reboot operation, never a command.', ['admin', 'infra'],
                ['type' => 'object', 'properties' => ['server_id' => $sid, 'reason' => ['type' => 'string']], 'required' => ['server_id', 'reason']], ['server_id' => ['required', 'regex:/^[0-9a-z]{26}$/'], 'reason' => ['required', 'string', 'min:5', 'max:300']],
                function (array $a): array {
                    $s = DB::table('servers')->where('id', $a['server_id'])->first(['hostname', 'status']) ?? abort(404);
                    abort_unless($s->status === 'active', 422, 'Only active servers can be rebooted.');

                    return ['summary' => "Gracefully reboot server {$s->hostname}: ".$a['reason'], 'params' => $a];
                }, 'services.manage', 'proposal', 'server.reboot'),
        ];
    }
}

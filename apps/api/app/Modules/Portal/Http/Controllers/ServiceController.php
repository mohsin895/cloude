<?php

declare(strict_types=1);

namespace App\Modules\Portal\Http\Controllers;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\Companies\Services\OrganizationContext;
use App\Modules\Portal\Services\ListQuery;
use App\Modules\Portal\Services\ServiceReader;
use App\Modules\Portal\Services\ServiceTypes;
use App\Modules\Provisioning\Models\ProvisioningJob;
use App\Modules\Provisioning\Models\Service;
use App\Modules\Subscriptions\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/** My Services, Hosting, VPS, VDS, GPU, Dedicated, SSL, Backups: one list with type filters, plus details. */
final class ServiceController
{
    public function __construct(private readonly ServiceReader $services) {}

    public function index(Request $request): Response
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('services.view');
        $filters = $request->validate([
            'type' => ['sometimes', 'nullable', Rule::in(ServiceTypes::all())],
            'status' => ['sometimes', 'nullable', 'array'],
            'status.*' => [Rule::in(['pending', 'provisioning', 'active', 'suspended', 'terminated', 'cancelled', 'failed'])],
            'location' => ['sometimes', 'nullable', 'string', 'max:16'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'include_terminated' => ['sometimes', 'boolean'],
        ]);
        $q = $this->services->filtered($ctx->organization->id, $filters);
        ListQuery::sort($q, $request, ['name' => DB::raw('coalesce(s.label, sv.hostname, d.fqdn, h.primary_domain, pl.name)'), 'status' => 's.status', 'created_at' => 's.created_at', 'next_due_at' => 'sub.next_due_at'], '-created_at');

        if (ListQuery::wantsCsv($request)) {
            return ListQuery::csv('services', ['ID', 'Name', 'Type', 'Product', 'Plan', 'Status', 'Location', 'IP address', 'Next due', 'Amount', 'Currency', 'Cycle', 'Created'],
                (function () use ($q) {
                    foreach ($q->limit(ListQuery::CSV_LIMIT)->cursor() as $r) {
                        $s = $this->services->present($r);
                        yield [$s['id'], $s['name'], $s['type'], $s['product']['name'], $s['plan']['name'], $s['status'], $s['location']['code'] ?? '', $s['primary_ip'] ?? '',
                            $s['billing']['next_due_at'] ?? '', ListQuery::decimal($r->sub_amount, $r->sub_currency), $s['billing']['currency'] ?? '', $s['billing']['cycle'] ?? '', $s['created_at']];
                    }
                })());
        }

        $page = $q->paginate(ListQuery::perPage($request));

        return ApiResponse::ok($page->through(fn ($r) => $this->services->present($r)), [
            'counts' => DB::table('services as s')->join('products as p', 'p.id', '=', 's.product_id')
                ->where('s.organization_id', $ctx->organization->id)->whereNotIn('s.status', ['terminated', 'cancelled'])
                ->select('p.slug', DB::raw('count(*) as n'))->groupBy('p.slug')->pluck('n', 'slug')
                ->reduce(function ($acc, $n, $slug) {
                    $t = ServiceTypes::of($slug);
                    $acc[$t] = ($acc[$t] ?? 0) + (int) $n;

                    return $acc;
                }, []),
        ]);
    }

    public function show(Request $request, string $organization, string $service): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('services.view');
        $r = $this->services->findOrFail($ctx->organization->id, $service);
        $data = $this->services->present($r);

        $server = DB::table('servers')->where('service_id', $r->id)->first();
        if ($server) {
            $data['server'] = [
                'hostname' => $server->hostname, 'virtualization' => $server->virtualization, 'power_state' => $server->power_state,
                'console_available' => (bool) $server->console_available,
                'os' => DB::table('os_templates')->where('id', $server->os_template_id)->value('name'),
                'ip_addresses' => DB::table('server_ip_addresses')->where('server_id', $server->id)->orderByDesc('is_primary')->orderBy('version')
                    ->get(['address', 'version', 'is_primary', 'rdns'])->map(fn ($i) => ['address' => $i->address, 'version' => (int) $i->version, 'primary' => (bool) $i->is_primary, 'rdns' => $i->rdns]),
                'gpus' => DB::table('gpu_allocations as g')->join('gpu_models as m', 'm.id', '=', 'g.gpu_model_id')->where('g.server_id', $server->id)
                    ->get(['m.vendor', 'm.name', 'm.memory_gb', 'g.count'])->map(fn ($g) => ['model' => trim($g->vendor.' '.$g->name), 'memory_gb' => (int) $g->memory_gb, 'count' => (int) $g->count]),
            ];
        }
        $hosting = DB::table('hosting_accounts')->where('service_id', $r->id)->first();
        if ($hosting) {
            $data['hosting'] = [
                'id' => $hosting->id, 'status' => $hosting->status ?? 'unmanaged', 'managed' => ($hosting->status ?? 'unmanaged') !== 'unmanaged' && $hosting->hosting_server_id !== null,
                'username' => $hosting->panel_username, 'primary_domain' => $hosting->primary_domain,
                'disk_limit_mb' => $hosting->disk_limit_mb ? (int) $hosting->disk_limit_mb : null,
                'bandwidth_limit_mb' => $hosting->bandwidth_limit_mb ? (int) $hosting->bandwidth_limit_mb : null,
                'usage' => $hosting->usage ? json_decode($hosting->usage, true) : null,
                'usage_synced_at' => $this->services->iso($hosting->usage_synced_at),
            ];
        }
        $data['specs'] = json_decode((string) $r->plan_specs, true) ?: [];
        $data['metrics'] = DB::table('usage_samples')->where('service_id', $r->id)->where('sampled_at', '>=', now()->subDays(30))->distinct()->orderBy('metric')->pluck('metric');
        $data['jobs'] = ProvisioningJob::query()->where('service_id', $r->id)->orderByDesc('created_at')->limit(10)->get()
            ->map(fn (ProvisioningJob $j) => ['id' => $j->id, 'action' => $j->action, 'operation' => $j->request['operation'] ?? null, 'status' => $j->status,
                'created_at' => $this->services->iso((string) $j->getRawOriginal('created_at')), 'finished_at' => $this->services->iso($j->getRawOriginal('finished_at'))]);
        $data['open_tickets'] = DB::table('tickets')->where(['organization_id' => $ctx->organization->id, 'service_id' => $r->id])->whereNotIn('status', ['resolved', 'closed'])->count();
        $data['can_manage'] = $ctx->can('services.manage');

        return ApiResponse::ok($data);
    }

    /**
     * Usage series for a chart, averaged into buckets: 24h → hourly, 7d → 4-hourly, 30d → daily.
     * Values are what the provider reported; a gap means no sample was received.
     */
    public function usage(Request $request, string $organization, string $service): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('services.view');
        $r = $this->services->findOrFail($ctx->organization->id, $service);
        $data = $request->validate(['metric' => ['required', 'string', 'max:64'], 'range' => ['sometimes', Rule::in(['24h', '7d', '30d'])]]);
        $range = $data['range'] ?? '7d';
        [$since, $bucket] = match ($range) {
            '24h' => [now()->subDay(), 3600], '30d' => [now()->subDays(30), 86400], default => [now()->subDays(7), 14400]
        };

        $points = DB::table('usage_samples')->where(['service_id' => $r->id, 'metric' => $data['metric']])->where('sampled_at', '>=', $since)
            ->selectRaw('to_timestamp(floor(extract(epoch from sampled_at) / ?) * ?) as t, avg(value) as v, max(value) as max', [$bucket, $bucket])
            ->groupBy('t')->orderBy('t')->get()
            ->map(fn ($p) => ['t' => $this->services->iso($p->t), 'v' => round((float) $p->v, 2), 'max' => round((float) $p->max, 2)]);

        return ApiResponse::ok(['metric' => $data['metric'], 'range' => $range, 'unit' => self::unit($data['metric']), 'points' => $points]);
    }

    /**
     * Power operations. They are queued as provisioning jobs; with the manual provider our operations
     * team performs them. The response says so — the panel never shows a state the server hasn't reported.
     */
    public function action(Request $request, string $organization, string $service, AuditLogger $audit): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('services.manage');
        $data = $request->validate(['operation' => ['required', Rule::in(['start', 'stop', 'reboot'])]]);
        $r = $this->services->findOrFail($ctx->organization->id, $service);
        if (! in_array(ServiceTypes::of($r->product_slug), ServiceTypes::SERVER_TYPES, true) || $r->hostname === null) {
            throw ApiException::make('service.action_unsupported', 'Power controls are only available for servers.', 422);
        }
        if ($r->status !== 'active') {
            throw ApiException::make('service.not_active', 'This service is not active.', 409);
        }
        $pending = ProvisioningJob::query()->where('service_id', $r->id)->whereIn('status', ['queued', 'running', 'retrying'])->exists();
        if ($pending) {
            throw ApiException::make('service.job_pending', 'Another operation on this server is still in progress.', 409);
        }
        $manual = DB::table('services as s')->join('provider_accounts as pa', 'pa.id', '=', 's.provider_account_id')->join('providers as pr', 'pr.id', '=', 'pa.provider_id')
            ->where('s.id', $r->id)->value('pr.adapter') === 'manual';

        $job = ProvisioningJob::query()->create([
            'service_id' => $r->id, 'action' => 'power', 'status' => 'queued', 'idempotency_key' => 'power:'.$r->id.':'.Str::ulid(),
            'request' => ['operation' => $data['operation']],
            'requested_by_type' => $request->user()->getMorphClass(), 'requested_by_id' => $request->user()->getKey(),
        ]);
        $audit->record('service.power_requested', Service::query()->find($r->id), null, ['operation' => $data['operation']], ['job_id' => $job->id]);

        return ApiResponse::accepted([
            'job_id' => $job->id, 'status' => 'queued', 'operation' => $data['operation'],
            'message' => $manual
                ? 'Request received. Our operations team carries out power operations for this server and will update its status.'
                : 'Request queued. The server status updates when the operation completes.',
        ]);
    }

    /** Cancellation at the end of the paid period (no refund logic here; billing rules apply in a later phase). */
    public function requestCancellation(Request $request, string $organization, string $service, AuditLogger $audit): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('services.manage');
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $r = $this->services->findOrFail($ctx->organization->id, $service);
        if (in_array($r->status, ['terminated', 'cancelled'], true)) {
            throw ApiException::make('service.not_cancellable', 'This service has already ended.', 409);
        }
        DB::transaction(function () use ($r, $data, $audit) {
            $model = Service::query()->findOrFail($r->id);
            $model->forceFill(['cancel_requested_at' => now()])->save();
            if ($r->subscription_id) {
                $sub = Subscription::query()->findOrFail($r->subscription_id);
                $sub->forceFill(['cancel_at' => $sub->current_period_end, 'auto_renew' => false])->save();
            }
            $audit->record('service.cancellation_requested', $model, null, null, ['reason' => $data['reason']]);
        });

        return ApiResponse::ok($this->services->present($this->services->findOrFail($ctx->organization->id, $service)));
    }

    public function withdrawCancellation(Request $request, string $organization, string $service, AuditLogger $audit): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('services.manage');
        $r = $this->services->findOrFail($ctx->organization->id, $service);
        if ($r->cancel_requested_at === null || ($r->cancel_at !== null && CarbonImmutable::parse($r->cancel_at)->isPast())) {
            throw ApiException::make('service.no_pending_cancellation', 'There is no pending cancellation to withdraw.', 409);
        }
        DB::transaction(function () use ($r, $audit) {
            $model = Service::query()->findOrFail($r->id);
            $model->forceFill(['cancel_requested_at' => null])->save();
            if ($r->subscription_id) {
                Subscription::query()->whereKey($r->subscription_id)->first()?->forceFill(['cancel_at' => null, 'auto_renew' => true])->save();
            }
            $audit->record('service.cancellation_withdrawn', $model);
        });

        return ApiResponse::ok($this->services->present($this->services->findOrFail($ctx->organization->id, $service)));
    }

    private static function unit(string $metric): string
    {
        return match (true) {
            str_ends_with($metric, '_percent') => '%',
            str_ends_with($metric, '_mb') => 'MB',
            str_ends_with($metric, '_gb') => 'GB',
            str_ends_with($metric, '_mbps') => 'Mbps',
            default => '',
        };
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Compute\Http\Controllers\Admin;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\Compute\Models\ComputeOperation;
use App\Modules\Compute\Providers\ComputeAdapter;
use App\Modules\Compute\Providers\ComputeException;
use App\Modules\Compute\Providers\ComputeFactory;
use App\Modules\Compute\Providers\HetznerRobotAdapter;
use App\Modules\Compute\Providers\ProviderHttp;
use App\Modules\Compute\Providers\ServerRef;
use App\Modules\Compute\Services\ComputeOperations;
use App\Modules\Compute\Services\ComputeReader;
use App\Modules\Compute\Services\ComputeRules;
use App\Modules\Compute\Services\ComputeSync;
use App\Modules\Compute\Services\ServerStateMachine;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Portal\Services\ListQuery;
use App\Modules\Providers\Models\ProviderAccount;
use App\Modules\Servers\Models\Server;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * The staff compute console. Reads need services.view; everything that changes a provider account, a
 * profile, a server or the GPU inventory needs compute.manage. Credentials are write-only: no endpoint
 * returns them, and every provider call is logged redacted per operation.
 */
final class ComputeAdminController
{
    /** adapter => required credential keys */
    private const CREDENTIALS = ['proxmox' => ['token_id', 'token_secret'], 'hetzner_cloud' => ['api_token'], 'hetzner_robot' => ['username', 'password'], 'solusvm' => ['api_token'], 'virtualizor' => ['api_key', 'api_pass']];

    public function __construct(private readonly ComputeOperations $ops, private readonly ComputeReader $reader, private readonly ComputeSync $sync, private readonly ServerStateMachine $machine) {}

    // ---- accounts ------------------------------------------------------------------------------------

    public function matrix(): JsonResponse
    {
        return ApiResponse::ok(['features' => ComputeAdapter::FEATURES, 'providers' => ComputeFactory::matrix()]);
    }

    public function accounts(): JsonResponse
    {
        $rows = ProviderAccount::query()->with('provider')->whereHas('provider', fn ($q) => $q->whereIn('adapter', array_keys(ComputeFactory::ADAPTERS)))->orderBy('label')->get();

        return ApiResponse::ok($rows->map(fn (ProviderAccount $a) => $this->account($a))->all());
    }

    public function storeAccount(Request $request): JsonResponse
    {
        $d = $request->validate(['adapter' => ['required', Rule::in(array_keys(ComputeFactory::ADAPTERS))], 'label' => ['required', 'string', 'max:120'], 'endpoint' => ['nullable', 'string', 'max:255'],
            'credentials' => ['required', 'array'], 'settings' => ['nullable', 'array'], 'requests_per_minute' => ['nullable', 'integer', 'min:1', 'max:6000'], 'verify_tls' => ['nullable', 'boolean']]);
        $this->checkCredentials($d['adapter'], (array) $d['credentials']);
        $this->checkEndpoint($d['adapter'], $d['endpoint'] ?? null);
        $provider = DB::table('providers')->where('adapter', $d['adapter'])->first() ?? throw ApiException::make('compute.provider_missing', 'Run the providers seeder first.', 409);
        $a = ProviderAccount::query()->create(['provider_id' => $provider->id, 'label' => $d['label'], 'endpoint' => $d['endpoint'] ?? null, 'credentials' => $this->cleanCredentials((array) $d['credentials']),
            'settings' => $d['settings'] ?? [], 'requests_per_minute' => $d['requests_per_minute'] ?? 60, 'verify_tls' => $d['verify_tls'] ?? true, 'status' => 'active']);

        return ApiResponse::created($this->account($a->load('provider')));
    }

    public function updateAccount(Request $request, string $account): JsonResponse
    {
        $a = ProviderAccount::query()->with('provider')->findOrFail($account);
        $d = $request->validate(['label' => ['sometimes', 'string', 'max:120'], 'endpoint' => ['sometimes', 'nullable', 'string', 'max:255'], 'credentials' => ['sometimes', 'array'], 'settings' => ['sometimes', 'array'],
            'requests_per_minute' => ['sometimes', 'integer', 'min:1', 'max:6000'], 'verify_tls' => ['sometimes', 'boolean'], 'status' => ['sometimes', Rule::in(['active', 'disabled'])]]);
        $adapter = (string) $a->provider?->adapter;
        if (isset($d['credentials'])) {
            $merged = array_merge((array) $a->credentials, array_filter((array) $d['credentials'], fn ($v) => $v !== null && $v !== ''));
            $this->checkCredentials($adapter, $merged);
            $d['credentials'] = $this->cleanCredentials($merged);
        }
        if (array_key_exists('endpoint', $d)) {
            $this->checkEndpoint($adapter, $d['endpoint']);
        }
        $a->forceFill($d + ($d['credentials'] ?? null ? ['last_check_ok' => null] : []))->save();

        return ApiResponse::ok($this->account($a->refresh()->load('provider')));
    }

    public function verifyAccount(string $account): JsonResponse
    {
        $a = ProviderAccount::query()->with('provider')->findOrFail($account);
        try {
            $r = ComputeFactory::for($a)->verify();
            $a->forceFill(['last_check_ok' => true, 'last_health_at' => now(), 'last_health_message' => 'OK: '.($r['detail'] ?? ''), 'status' => $a->status === 'error' ? 'active' : $a->status])->save();
        } catch (ComputeException $e) {
            $a->forceFill(['last_check_ok' => false, 'last_health_at' => now(), 'last_health_message' => $e->getMessage(), 'status' => $e->kind === 'config' && $a->status === 'active' ? 'error' : $a->status])->save();
        }

        return ApiResponse::ok($this->account($a->refresh()->load('provider')));
    }

    /** Reads the provider's image list; new images arrive inactive so staff choose what customers see. */
    public function syncImages(string $account): JsonResponse
    {
        $a = ProviderAccount::query()->with('provider')->findOrFail($account);
        try {
            $images = ComputeFactory::for($a)->images();
        } catch (ComputeException $e) {
            throw ApiException::make('compute.provider', $e->getMessage(), $e->kind === 'config' ? 422 : 502);
        }
        $new = 0;
        foreach ($images as $i) {
            $slug = Str::limit(Str::slug($i['ref']), 80, '');
            $row = DB::table('os_templates')->where(['provider_account_id' => $a->id, 'slug' => $slug])->first();
            if ($row) {
                DB::table('os_templates')->where('id', $row->id)->update(['provider_ref' => $i['ref'], 'min_disk_gb' => $i['min_disk_gb'], 'updated_at' => now()]);

                continue;
            }
            DB::table('os_templates')->insert(['id' => strtolower((string) Str::ulid()), 'provider_account_id' => $a->id, 'slug' => $slug, 'name' => Str::limit($i['name'], 120, ''), 'family' => $i['family'], 'version' => $i['version'],
                'active' => false, 'kind' => 'base', 'provider_ref' => $i['ref'], 'min_disk_gb' => $i['min_disk_gb'], 'sort' => 100, 'created_at' => now(), 'updated_at' => now()]);
            $new++;
        }

        return ApiResponse::ok(['seen' => count($images), 'added' => $new]);
    }

    public function osTemplates(Request $request): JsonResponse
    {
        $q = DB::table('os_templates')->when($request->query('account'), fn ($w, $v) => $w->where('provider_account_id', $v))->orderBy('sort')->orderBy('name');

        return ApiResponse::ok($q->paginate(ListQuery::perPage($request)));
    }

    public function updateOsTemplate(Request $request, string $template): JsonResponse
    {
        $d = $request->validate(['name' => ['sometimes', 'string', 'max:120'], 'active' => ['sometimes', 'boolean'], 'kind' => ['sometimes', Rule::in(['base', 'gpu_driver', 'app'])],
            'family' => ['sometimes', Rule::in(['linux', 'windows', 'app'])], 'driver_version' => ['sometimes', 'nullable', 'string', 'max:40'], 'cuda_version' => ['sometimes', 'nullable', 'string', 'max:40'],
            'gpu_vendor' => ['sometimes', 'nullable', 'string', 'max:60'], 'min_disk_gb' => ['sometimes', 'nullable', 'integer', 'min:1'], 'sort' => ['sometimes', 'integer'], 'provider_ref' => ['sometimes', 'string', 'max:191']]);
        $n = DB::table('os_templates')->where('id', $template)->update($d + ['updated_at' => now()]);
        if (! $n) {
            throw ApiException::make('compute.not_found', 'Image not found.', 404);
        }

        return ApiResponse::ok((array) DB::table('os_templates')->find($template));
    }

    // ---- profiles ------------------------------------------------------------------------------------

    public function profiles(): JsonResponse
    {
        return ApiResponse::ok(DB::table('compute_profiles as c')->join('plans as p', 'p.id', '=', 'c.plan_id')->join('provider_accounts as a', 'a.id', '=', 'c.provider_account_id')
            ->orderBy('p.name')->get(['c.id', 'c.plan_id', 'p.name as plan', 'c.provider_account_id', 'a.label as account', 'c.location_id', 'c.kind', 'c.spec', 'c.active'])
            ->map(fn ($r) => (array) $r + ['spec' => json_decode((string) $r->spec, true)])->all(), [
                'plans' => DB::table('plans as p')->join('products as pr', 'pr.id', '=', 'p.product_id')->where('pr.kind', 'server')->orderBy('pr.name')->orderBy('p.name')->get(['p.id', 'p.name', 'pr.name as product'])
                    ->map(fn ($r) => ['id' => $r->id, 'label' => $r->product.' — '.$r->name])->all(),
                'locations' => DB::table('locations')->orderBy('city')->get(['id', 'city', 'country_code'])->map(fn ($r) => ['id' => $r->id, 'label' => $r->city.', '.$r->country_code])->all(),
                'gpu_models' => DB::table('gpu_models')->where('active', true)->orderBy('name')->get(['id', 'name', 'memory_gb'])->map(fn ($r) => ['id' => $r->id, 'label' => $r->name.' ('.$r->memory_gb.' GB)'])->all(),
            ]);
    }

    public function saveProfile(Request $request, ?string $profile = null): JsonResponse
    {
        $d = $request->validate(['plan_id' => [$profile ? 'sometimes' : 'required', 'string', 'size:26', 'exists:plans,id'], 'provider_account_id' => [$profile ? 'sometimes' : 'required', 'string', 'size:26', 'exists:provider_accounts,id'],
            'location_id' => ['nullable', 'string', 'size:26', 'exists:locations,id'], 'kind' => [$profile ? 'sometimes' : 'required', Rule::in(['vps', 'vds', 'dedicated', 'gpu'])], 'active' => ['sometimes', 'boolean'],
            'spec' => [$profile ? 'sometimes' : 'required', 'array'], 'spec.plan' => ['nullable', 'string', 'max:120'], 'spec.vcpu' => ['nullable', 'integer', 'min:1', 'max:1024'], 'spec.ram_mb' => ['nullable', 'integer', 'min:128'],
            'spec.disk_gb' => ['nullable', 'integer', 'min:1'], 'spec.bandwidth_gb' => ['nullable', 'integer', 'min:0'], 'spec.gpu_model_id' => ['nullable', 'string', 'size:26', 'exists:gpu_models,id'],
            'spec.gpu_count' => ['nullable', 'integer', 'min:1', 'max:16'], 'spec.max_snapshots' => ['nullable', 'integer', 'min:0', 'max:50'], 'spec.max_backups' => ['nullable', 'integer', 'min:0', 'max:50'],
            'spec.location' => ['nullable', 'string', 'max:60'], 'spec.node' => ['nullable', 'string', 'max:120'], 'spec.ipconfig0' => ['nullable', 'string', 'max:200'], 'spec.ciuser' => ['nullable', 'string', 'max:32'],
            'spec.default_os_template_id' => ['nullable', 'string', 'size:26'], 'spec.upgrade_disk' => ['nullable', 'boolean'], 'spec.ipv6' => ['nullable', 'boolean']]);
        $existing = $profile ? DB::table('compute_profiles')->where('id', $profile)->first() ?? throw ApiException::make('compute.not_found', 'Profile not found.', 404) : null;
        $kind = $d['kind'] ?? $existing?->kind;
        $accountId = $d['provider_account_id'] ?? $existing?->provider_account_id;
        $spec = array_filter((array) ($d['spec'] ?? json_decode((string) $existing?->spec, true)), fn ($v) => $v !== null);
        $account = ProviderAccount::query()->with('provider')->findOrFail($accountId);
        $caps = ComputeFactory::for($account)->capabilities();
        if ($kind === 'gpu' && (empty($spec['gpu_model_id']) || ! ($caps['gpu'] ?? false))) {
            throw ApiException::make('compute.profile', 'GPU profiles need a GPU model and a provider integration that can attach GPUs (Proxmox).', 422);
        }
        if ($kind !== 'dedicated' && (empty($spec['vcpu']) || empty($spec['ram_mb']) || empty($spec['disk_gb']))) {
            throw ApiException::make('compute.profile', 'Set the vCPU, RAM and disk the plan includes.', 422);
        }
        if ($kind !== 'dedicated' && ($caps['create'] ?? false) && empty($spec['plan']) && $account->provider?->adapter !== 'proxmox') {
            throw ApiException::make('compute.profile', 'Name the provider plan or server type this profile creates.', 422);
        }
        $row = ['plan_id' => $d['plan_id'] ?? $existing?->plan_id, 'provider_account_id' => $accountId, 'location_id' => array_key_exists('location_id', $d) ? $d['location_id'] : $existing?->location_id,
            'kind' => $kind, 'spec' => json_encode($spec), 'active' => $d['active'] ?? ($existing ? (bool) $existing->active : true), 'updated_at' => now()];
        try {
            if ($existing) {
                DB::table('compute_profiles')->where('id', $profile)->update($row);
                $id = $profile;
            } else {
                DB::table('compute_profiles')->insert($row + ['id' => $id = strtolower((string) Str::ulid()), 'created_at' => now()]);
            }
        } catch (UniqueConstraintViolationException) {
            throw ApiException::make('compute.profile_exists', 'This plan already has a profile for that account and location.', 409);
        }

        return ApiResponse::ok((array) DB::table('compute_profiles')->find($id) + ['spec' => $spec], [], $existing ? 200 : 201);
    }

    // ---- servers -------------------------------------------------------------------------------------

    public function servers(Request $request): JsonResponse
    {
        $q = Server::query()->where('managed', true)->when($request->query('status'), fn ($w, $s) => $w->whereIn('status', explode(',', (string) $s)))
            ->when($request->query('account'), fn ($w, $a) => $w->where('provider_account_id', $a))->when($request->query('organization'), fn ($w, $o) => $w->where('organization_id', $o))
            ->when($request->query('q'), fn ($w, $t) => $w->where('hostname', 'ilike', '%'.str_replace(['%', '_'], ['\%', '\_'], (string) $t).'%'))->orderByDesc('created_at');

        return ApiResponse::ok($q->paginate(ListQuery::perPage($request))->through(fn (Server $s) => $this->reader->server($s, true)), ['counts' => Server::query()->where('managed', true)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')]);
    }

    public function server(string $server): JsonResponse
    {
        $s = Server::query()->findOrFail($server);
        $events = DB::table('server_events')->where('server_id', $s->id)->orderByDesc('created_at')->limit(200)->get()->map(fn ($e) => $this->reader->event($e, true))->all();
        $ops = ComputeOperation::query()->where('server_id', $s->id)->orderByDesc('created_at')->limit(50)->get()->map(fn ($o) => $this->reader->operation($o, true))->all();

        return ApiResponse::ok($this->reader->server($s, true) + ['events' => $events, 'operations' => $ops]);
    }

    /** Links hardware or a VPS that already exists at the provider to a paid service. The provider must confirm it exists. */
    public function link(Request $request): JsonResponse
    {
        $d = $request->validate(['service_id' => ['required', 'string', 'size:26', 'exists:services,id'], 'provider_account_id' => ['required', 'string', 'size:26', 'exists:provider_accounts,id'],
            'provider_ref' => ['required', 'string', 'max:191'], 'provider_node' => ['nullable', 'string', 'max:120'], 'hostname' => ['required', 'string', 'regex:/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/'],
            'kind' => ['required', Rule::in(['vps', 'vds', 'dedicated', 'gpu'])], 'vcpu' => ['required', 'integer', 'min:1'], 'ram_mb' => ['required', 'integer', 'min:128'], 'disk_gb' => ['required', 'integer', 'min:1'],
            'os_template_id' => ['nullable', 'string', 'size:26'], 'bandwidth_limit_gb' => ['nullable', 'integer', 'min:0']]);
        $service = DB::table('services')->where('id', $d['service_id'])->first() ?? throw ApiException::make('compute.not_found', 'Service not found.', 404);
        if (DB::table('servers')->where('service_id', $service->id)->whereNot('status', 'terminated')->exists() && ! DB::table('servers')->where('service_id', $service->id)->where('managed', false)->exists()) {
            throw ApiException::make('compute.exists', 'This service already has a server.', 409);
        }
        $account = ProviderAccount::query()->with('provider')->findOrFail($d['provider_account_id']);
        try {
            $info = ComputeFactory::for($account)->info(new ServerRef($d['provider_ref'], $d['provider_node'] ?? null, $d['hostname']));
        } catch (ComputeException $e) {
            throw ApiException::make('compute.provider', 'The provider could not confirm this server: '.$e->getMessage(), 422);
        }
        if ($info === null) {
            throw ApiException::make('compute.not_found', 'The provider does not list a server with that reference.', 422);
        }
        $server = DB::transaction(function () use ($d, $service, $info, $request) {
            $server = Server::query()->where('service_id', $service->id)->lockForUpdate()->first() ?? new Server(['service_id' => $service->id]);
            $server->forceFill(['organization_id' => $service->organization_id, 'hostname' => $d['hostname'], 'os_template_id' => $d['os_template_id'] ?? $server->os_template_id,
                'virtualization' => $d['kind'] === 'dedicated' ? 'dedicated' : ($d['kind'] === 'vds' ? 'vds' : 'kvm'), 'vcpu' => $d['vcpu'], 'ram_mb' => $d['ram_mb'], 'disk_gb' => $d['disk_gb'],
                'provider_account_id' => $d['provider_account_id'], 'provider_ref' => $d['provider_ref'], 'provider_node' => $d['provider_node'] ?? $info['node'] ?? null, 'kind' => $d['kind'], 'managed' => true,
                'status' => 'active', 'status_message' => null, 'confirmed_at' => now(), 'power_state' => $info['power'], 'power_synced_at' => now(), 'bandwidth_limit_gb' => $d['bandwidth_limit_gb'] ?? null,
                'location_id' => $service->location_id])->save();
            DB::table('services')->where('id', $service->id)->update(['provider_account_id' => $d['provider_account_id'], 'provider_ref' => $d['provider_ref'], 'updated_at' => now()]);
            $this->machine->event($server, 'linked_by_staff', null, 'active', null, $request->user(), ['provider_ref' => $d['provider_ref']], $request->ip());

            return $server;
        });
        $this->sync->sync($server->refresh());

        return ApiResponse::created($this->reader->server($server->refresh(), true));
    }

    public function sync(string $server): JsonResponse
    {
        $s = Server::query()->findOrFail($server);

        return ApiResponse::ok(['synced' => $this->sync->sync($s)] + $this->reader->server($s->refresh(), true));
    }

    public function action(Request $request, string $server, string $action): JsonResponse
    {
        $s = Server::query()->where('managed', true)->findOrFail($server);
        if (! isset(ComputeRules::FEATURE[$action]) || $action === 'create') {
            throw ApiException::make('compute.unknown_action', 'Unknown action.', 404);
        }
        $params = [];
        if (in_array($action, ComputeRules::DESTRUCTIVE, true)) {
            ComputeRules::assertConfirmed($s, $action, (string) $request->input('confirm_hostname'));
        }
        switch ($action) {
            case 'reinstall':
                $os = DB::table('os_templates')->where(['id' => (string) $request->input('os_template_id'), 'active' => true, 'provider_account_id' => $s->provider_account_id])->first()
                    ?? throw ApiException::make('compute.os', 'Choose an active image of this provider account.', 422);
                $params = ['os_template_id' => $os->id];
                break;
            case 'suspend':
            case 'unsuspend':
                $params = ['reason' => Str::limit((string) $request->input('reason', 'Staff action'), 200, '')];
                break;
            case 'terminate':
                $params = ['reason' => Str::limit((string) $request->input('reason', 'Staff termination'), 200, '')];
                break;
            case 'resize':
                $d = $request->validate(['compute_profile_id' => ['required', 'string', 'size:26']]);
                $p = DB::table('compute_profiles')->where(['id' => $d['compute_profile_id'], 'active' => true, 'provider_account_id' => $s->provider_account_id])->first() ?? throw ApiException::make('compute.profile', 'Choose an active profile of this provider account.', 422);
                $spec = (array) json_decode((string) $p->spec, true);
                $params = ['plan' => (string) ($spec['plan'] ?? ''), 'vcpu' => (int) ($spec['vcpu'] ?? $s->vcpu), 'ram_mb' => (int) ($spec['ram_mb'] ?? $s->ram_mb), 'disk_gb' => max((int) ($spec['disk_gb'] ?? 0), $s->disk_gb),
                    'upgrade_disk' => ((int) ($spec['disk_gb'] ?? 0)) >= $s->disk_gb, 'compute_profile_id' => $p->id];
                break;
            case 'gpu_attach':
            case 'gpu_detach':
                $d = $request->validate(['gpu_device_id' => ['required', 'string', 'size:26']]);
                $dev = DB::table('gpu_devices')->where('id', $d['gpu_device_id'])->where('provider_account_id', $s->provider_account_id)->first() ?? throw ApiException::make('compute.not_found', 'GPU device not found.', 404);
                if ($action === 'gpu_attach' && ($dev->status !== 'free' || ($s->provider_node && $dev->node !== $s->provider_node))) {
                    throw ApiException::make('gpu.unavailable', 'That device is not free on this server\'s node.', 409);
                }
                if ($action === 'gpu_detach' && $dev->server_id !== $s->id) {
                    throw ApiException::make('gpu.unavailable', 'That device is not attached to this server.', 409);
                }
                $params = ['gpu_device_id' => $dev->id, 'device_ref' => $dev->device_ref, 'gpu_model_id' => $dev->gpu_model_id];
                break;
            case 'snapshot_create': case 'snapshot_delete': case 'snapshot_restore': case 'backup_create': case 'backup_delete': case 'backup_restore': case 'firewall': case 'rdns':
                throw ApiException::make('compute.customer_only', 'This is managed by the customer in their dashboard.', 422);
        }
        $key = (string) $request->header('Idempotency-Key');
        $staff = $request->user();
        $op = $this->ops->enqueue($s, $action, $params, [], $key !== '' ? "staff:{$s->id}:{$action}:".hash('sha256', $key) : null, $staff instanceof StaffUser ? $staff : null, $request->ip());

        return ApiResponse::accepted($this->reader->operation($op, true));
    }

    // ---- operations ----------------------------------------------------------------------------------

    public function operations(Request $request): JsonResponse
    {
        $q = ComputeOperation::query()->when($request->query('status'), fn ($w, $s) => $w->whereIn('status', explode(',', (string) $s)))
            ->when($request->query('server'), fn ($w, $s) => $w->where('server_id', $s))->when($request->query('account'), fn ($w, $a) => $w->where('provider_account_id', $a))->orderByDesc('created_at');

        return ApiResponse::ok($q->paginate(ListQuery::perPage($request))->through(fn (ComputeOperation $o) => $this->reader->operation($o, true) + ['hostname' => $o->server_id ? DB::table('servers')->where('id', $o->server_id)->value('hostname') : null]),
            ['counts' => ComputeOperation::query()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')]);
    }

    public function operation(string $operation): JsonResponse
    {
        $o = ComputeOperation::query()->findOrFail($operation);

        return ApiResponse::ok($this->reader->operation($o, true) + ['logs' => DB::table('compute_operation_logs')->where('compute_operation_id', $o->id)->orderBy('created_at')
            ->get(['attempt', 'method', 'url', 'status_code', 'duration_ms', 'rate_limit_remaining', 'request_excerpt', 'response_excerpt', 'error', 'created_at'])->all()]);
    }

    public function retry(string $operation): JsonResponse
    {
        $o = ComputeOperation::query()->findOrFail($operation);
        if (! in_array($o->status, ['failed', 'dead'], true)) {
            throw ApiException::make('compute.state', 'Only failed operations can be retried.', 409);
        }
        if ($o->error_kind === 'ambiguous' && $o->action === 'create') {
            // the retry looks the server up by name first, so a half-finished create is adopted, never duplicated
        }

        return ApiResponse::accepted($this->reader->operation($this->ops->retry($o), true));
    }

    public function cancel(Request $request, string $operation): JsonResponse
    {
        $o = ComputeOperation::query()->findOrFail($operation);
        $d = $request->validate(['reason' => ['required', 'string', 'max:300']]);
        $this->ops->cancel($o, $request->user(), $d['reason']);

        return ApiResponse::ok($this->reader->operation($o->refresh(), true));
    }

    // ---- GPU -----------------------------------------------------------------------------------------

    public function gpuModels(): JsonResponse
    {
        return ApiResponse::ok(DB::table('gpu_models')->orderBy('vendor')->orderBy('name')->get()->map(fn ($m) => (array) $m)->all());
    }

    public function saveGpuModel(Request $request): JsonResponse
    {
        $d = $request->validate(['slug' => ['required', 'string', 'regex:/^[a-z0-9-]{2,80}$/'], 'vendor' => ['required', 'string', 'max:60'], 'name' => ['required', 'string', 'max:120'], 'memory_gb' => ['required', 'integer', 'min:1', 'max:2048'], 'active' => ['sometimes', 'boolean']]);
        DB::table('gpu_models')->updateOrInsert(['slug' => $d['slug']], $d + ['id' => strtolower((string) Str::ulid()), 'created_at' => now(), 'updated_at' => now()]);

        return ApiResponse::ok((array) DB::table('gpu_models')->where('slug', $d['slug'])->first());
    }

    public function gpuDevices(Request $request): JsonResponse
    {
        $q = DB::table('gpu_devices as d')->join('gpu_models as m', 'm.id', '=', 'd.gpu_model_id')->leftJoin('servers as s', 's.id', '=', 'd.server_id')
            ->when($request->query('account'), fn ($w, $a) => $w->where('d.provider_account_id', $a))->when($request->query('status'), fn ($w, $s) => $w->where('d.status', $s))->orderBy('d.node')->orderBy('d.device_ref');

        return ApiResponse::ok($q->get(['d.id', 'd.provider_account_id', 'd.node', 'd.device_ref', 'd.status', 'd.notes', 'd.server_id', 's.hostname', 'm.name as model', 'm.vendor', 'm.memory_gb'])->map(fn ($r) => (array) $r)->all());
    }

    public function gpuInventory(): JsonResponse
    {
        $rows = DB::table('gpu_devices as d')->join('gpu_models as m', 'm.id', '=', 'd.gpu_model_id')->groupBy('m.id', 'm.name', 'm.vendor', 'm.memory_gb', 'd.status')
            ->selectRaw('m.id, m.name, m.vendor, m.memory_gb, d.status, count(*) as n')->get()->groupBy('id');

        return ApiResponse::ok($rows->map(fn ($g) => ['model_id' => $g[0]->id, 'model' => $g[0]->name, 'vendor' => $g[0]->vendor, 'vram_gb' => (int) $g[0]->memory_gb,
            'free' => (int) ($g->firstWhere('status', 'free')->n ?? 0), 'allocated' => (int) ($g->firstWhere('status', 'allocated')->n ?? 0), 'maintenance' => (int) ($g->firstWhere('status', 'maintenance')->n ?? 0),
            'retired' => (int) ($g->firstWhere('status', 'retired')->n ?? 0)])->values()->all());
    }

    public function addGpuDevice(Request $request): JsonResponse
    {
        $d = $request->validate(['provider_account_id' => ['required', 'string', 'size:26', 'exists:provider_accounts,id'], 'gpu_model_id' => ['required', 'string', 'size:26', 'exists:gpu_models,id'],
            'node' => ['required', 'string', 'max:120'], 'device_ref' => ['required', 'string', 'max:191', 'regex:/^[A-Za-z0-9._:\/-]+$/'], 'notes' => ['nullable', 'string', 'max:500']]);
        if (DB::table('gpu_devices')->where(['provider_account_id' => $d['provider_account_id'], 'node' => $d['node'], 'device_ref' => $d['device_ref']])->exists()) {
            throw ApiException::make('gpu.exists', 'That device is already registered on this node.', 409);
        }
        try {
            $id = strtolower((string) Str::ulid());
            DB::table('gpu_devices')->insert($d + ['id' => $id, 'status' => 'free', 'created_at' => now(), 'updated_at' => now()]);
        } catch (UniqueConstraintViolationException) {
            throw ApiException::make('gpu.exists', 'That device is already registered on this node.', 409);
        }

        return ApiResponse::created((array) DB::table('gpu_devices')->find($id));
    }

    public function updateGpuDevice(Request $request, string $device): JsonResponse
    {
        $d = $request->validate(['status' => ['sometimes', Rule::in(['free', 'maintenance', 'retired'])], 'notes' => ['sometimes', 'nullable', 'string', 'max:500']]);
        $row = DB::table('gpu_devices')->where('id', $device)->first() ?? throw ApiException::make('compute.not_found', 'Device not found.', 404);
        if ($row->status === 'allocated' && isset($d['status'])) {
            throw ApiException::make('gpu.allocated', 'Detach the device from its server first.', 409);
        }
        DB::table('gpu_devices')->where('id', $device)->update($d + ['updated_at' => now()]);

        return ApiResponse::ok((array) DB::table('gpu_devices')->find($device));
    }

    // ---- dedicated ordering --------------------------------------------------------------------------

    /** Orderable hardware from a dedicated provider (read only). */
    public function products(string $account): JsonResponse
    {
        $a = ProviderAccount::query()->with('provider')->findOrFail($account);
        $adapter = ComputeFactory::for($a);
        if (! ($adapter->capabilities()['order'] ?? false)) {
            throw ApiException::make('unsupported', 'This provider does not offer hardware ordering through the integration.', 422);
        }
        try {
            return ApiResponse::ok($adapter->products());
        } catch (ComputeException $e) {
            throw ApiException::make('compute.provider', $e->getMessage(), 502);
        }
    }

    /**
     * Orders a dedicated server. This commits money, so it is staff only and has two forms: a provider-side dry run
     * (test=true, orders nothing) and a real order that needs the product id typed back and an Idempotency-Key.
     */
    public function order(Request $request, string $account): JsonResponse
    {
        $d = $request->validate(['product_id' => ['required', 'string', 'max:100'], 'location' => ['nullable', 'string', 'max:40'], 'dist' => ['nullable', 'string', 'max:100'], 'lang' => ['nullable', 'string', 'max:10'],
            'comment' => ['nullable', 'string', 'max:200'], 'test' => ['required', 'boolean'], 'confirm_product' => ['required_if:test,false', 'nullable', 'string']]);
        $a = ProviderAccount::query()->with('provider')->findOrFail($account);
        $adapter = ComputeFactory::for($a);
        if (! $adapter instanceof HetznerRobotAdapter || ! ($adapter->capabilities()['order'] ?? false)) {
            throw ApiException::make('unsupported', 'This provider does not offer hardware ordering through the integration.', 422);
        }
        $test = (bool) $d['test'];
        $key = (string) $request->header('Idempotency-Key');
        if (! $test && ($key === '' || ($d['confirm_product'] ?? '') !== $d['product_id'])) {
            throw ApiException::make('confirmation_required', 'A real order needs an Idempotency-Key and the product id typed back to confirm.', 422);
        }
        $opKey = 'order:'.$a->id.':'.($key !== '' ? hash('sha256', $key) : bin2hex(random_bytes(8)));
        if ($existing = ComputeOperation::query()->where('idempotency_key', $opKey)->first()) {
            return ApiResponse::ok($this->reader->operation($existing, true));
        }
        $op = ComputeOperation::query()->create(['server_id' => null, 'provider_account_id' => $a->id, 'action' => $test ? 'order_test' : 'order_server', 'status' => 'running', 'stage' => 'perform', 'exclusive' => false,
            'attempts' => 1, 'max_attempts' => 1, 'polls' => 0, 'idempotency_key' => $opKey, 'params' => ['product_id' => $d['product_id'], 'location' => $d['location'] ?? null, 'dist' => $d['dist'] ?? null, 'test' => $test],
            'requested_by_type' => $request->user()?->getMorphClass(), 'requested_by_id' => $request->user()?->getKey(), 'request_ip' => $request->ip(), 'started_at' => now()]);
        ProviderHttp::$operationId = $op->id;
        ProviderHttp::$attempt = 1;
        try {
            $r = $adapter->order($d, $test);
            $op->forceFill(['status' => 'succeeded', 'result' => $r, 'finished_at' => now()])->save();
        } catch (ComputeException $e) {
            // A real order whose outcome is unknown must never be repeated automatically.
            $op->forceFill(['status' => 'failed', 'error' => $e->getMessage(), 'error_kind' => $test || $e->kind !== 'transient' ? $e->kind : 'ambiguous', 'finished_at' => now()])->save();
        } finally {
            ProviderHttp::$operationId = null;
            ProviderHttp::$attempt = 0;
        }

        return ApiResponse::ok($this->reader->operation($op->refresh(), true), [], $op->status === 'succeeded' ? 201 : 200);
    }

    // ---- helpers -------------------------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function account(ProviderAccount $a): array
    {
        $adapter = (string) $a->provider?->adapter;
        $caps = ComputeFactory::supports($adapter) ? ComputeFactory::for($a)->capabilities() : [];

        return ['id' => $a->id, 'label' => $a->label, 'adapter' => $adapter, 'provider' => $a->provider?->name, 'type' => $a->provider?->type, 'endpoint' => $a->endpoint, 'status' => $a->status,
            'verify_tls' => $a->verify_tls, 'requests_per_minute' => $a->requests_per_minute, 'settings' => $a->settings, 'credentials_set' => array_keys(array_filter((array) $a->credentials, fn ($v) => $v !== '' && $v !== null)),
            'last_check_ok' => $a->last_check_ok, 'last_health_at' => $a->last_health_at?->toIso8601String(), 'last_health_message' => $a->last_health_message, 'rate_limited_until' => $a->rate_limited_until?->toIso8601String(),
            'features' => array_keys(array_filter($caps)), 'servers' => DB::table('servers')->where('provider_account_id', $a->id)->whereNot('status', 'terminated')->count(),
            'gpu' => DB::table('gpu_devices')->where('provider_account_id', $a->id)->count()];
    }

    /** @param array<string, mixed> $c */
    private function checkCredentials(string $adapter, array $c): void
    {
        foreach (self::CREDENTIALS[$adapter] ?? [] as $k) {
            if (! isset($c[$k]) || ! is_string($c[$k]) || trim($c[$k]) === '') {
                throw ApiException::make('compute.credentials', "The credential {$k} is required for this provider.", 422);
            }
        }
    }

    /** @param array<string, mixed> $c @return array<string, string> only the keys the adapter reads */
    private function cleanCredentials(array $c): array
    {
        $keys = array_unique(array_merge(...array_values(self::CREDENTIALS)));

        return array_map(fn ($v) => trim((string) $v), array_intersect_key($c, array_flip($keys)));
    }

    private function checkEndpoint(string $adapter, ?string $endpoint): void
    {
        if (in_array($adapter, ['hetzner_cloud', 'hetzner_robot'], true) && ($endpoint === null || $endpoint === '')) {
            return;
        }
        if ($endpoint === null || $endpoint === '') {
            throw ApiException::make('compute.endpoint', 'This provider needs its API address (host and port).', 422);
        }
        try {
            ProviderHttp::assertSafeEndpoint($endpoint);
        } catch (ComputeException $e) {
            throw ApiException::make('compute.endpoint', $e->getMessage(), 422);
        }
    }
}

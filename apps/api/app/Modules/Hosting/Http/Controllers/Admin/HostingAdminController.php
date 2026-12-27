<?php

declare(strict_types=1);

namespace App\Modules\Hosting\Http\Controllers\Admin;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Core\Support\Time\TimePresenter;
use App\Modules\Hosting\Models\HostingAccount;
use App\Modules\Hosting\Models\HostingMigration;
use App\Modules\Hosting\Models\HostingOperation;
use App\Modules\Hosting\Models\HostingPackage;
use App\Modules\Hosting\Models\HostingServer;
use App\Modules\Hosting\Models\HostingWebhookEvent;
use App\Modules\Hosting\Panels\PanelException;
use App\Modules\Hosting\Panels\PanelFactory;
use App\Modules\Hosting\Services\HostingMigrations;
use App\Modules\Hosting\Services\HostingOperations;
use App\Modules\Hosting\Services\HostingReader;
use App\Modules\Hosting\Services\HostingRules;
use App\Modules\Hosting\Services\HostingServers;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Orders\Services\Fulfilment;
use App\Modules\Portal\Services\ListQuery;
use App\Modules\Provisioning\Models\ProvisioningJob;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Staff: panel servers (hosting.manage), packages (hosting.manage), accounts and operations
 * (services.view / services.manage), migrations and webhook events. Credentials are write-only.
 */
final class HostingAdminController
{
    public function __construct(private readonly HostingOperations $ops, private readonly HostingReader $reader, private readonly AuditLogger $audit, private readonly TimePresenter $time) {}

    // ---- Servers ------------------------------------------------------------------------------------

    public function servers(): JsonResponse
    {
        return ApiResponse::ok(HostingServer::query()->orderBy('name')->get()->map(fn (HostingServer $s) => $this->server($s))->all(), ['capabilities' => PanelFactory::matrix()]);
    }

    public function storeServer(Request $request): JsonResponse
    {
        $data = $this->validateServer($request, null);
        HostingServers::assertSafeHost($data['hostname']);
        $s = HostingServer::query()->create($data + ['status' => 'pending_test', 'webhook_secret' => Str::random(48)]);
        $this->audit->record('hosting.server_created', $s);
        $test = app(HostingServers::class)->test($s);

        return ApiResponse::created($this->server($s->refresh()) + ['test' => $test]);
    }

    public function updateServer(Request $request, string $server): JsonResponse
    {
        $s = HostingServer::query()->findOrFail($server);
        $data = $this->validateServer($request, $s);
        if (isset($data['hostname'])) {
            HostingServers::assertSafeHost($data['hostname']);
        }
        if (array_key_exists('credentials', $data) && ($data['credentials'] === null || $data['credentials'] === '')) {
            unset($data['credentials']); // blank = keep the stored secret
        }
        $connection = array_intersect(array_keys($data), ['hostname', 'port', 'username', 'credentials', 'verify_tls']);
        $s->forceFill($data + ($connection ? ['last_check_ok' => null, 'status' => $s->status === 'active' ? 'pending_test' : $s->status] : []))->save();
        $this->audit->record('hosting.server_updated', $s, null, ['fields' => array_keys($data)]);
        $test = $connection ? app(HostingServers::class)->test($s) : null;

        return ApiResponse::ok($this->server($s->refresh()) + ['test' => $test]);
    }

    public function testServer(string $server): JsonResponse
    {
        $s = HostingServer::query()->findOrFail($server);
        $test = app(HostingServers::class)->test($s);

        return ApiResponse::ok($this->server($s->refresh()) + ['test' => $test]);
    }

    public function serverStatus(Request $request, string $server): JsonResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(['active', 'maintenance', 'disabled'])]]);
        $s = HostingServer::query()->findOrFail($server);
        if ($data['status'] === 'active' && $s->last_check_ok !== true) {
            throw ApiException::make('hosting.server_untested', 'Run a successful connection test before using this server.', 409);
        }
        $s->forceFill(['status' => $data['status']])->save();
        $this->audit->record('hosting.server_'.$data['status'], $s);

        return ApiResponse::ok($this->server($s));
    }

    /** The webhook secret, for installing hook scripts on the server. Viewing or rotating it is audited. */
    public function webhookSecret(Request $request, string $server): JsonResponse
    {
        $s = HostingServer::query()->findOrFail($server);
        if ($request->isMethod('post')) {
            $s->forceFill(['webhook_secret' => Str::random(48)])->save();
            $this->audit->record('hosting.webhook_secret_rotated', $s);
        } else {
            $this->audit->record('hosting.webhook_secret_viewed', $s);
        }

        return ApiResponse::ok(['url' => url('/api/v1/hosting/webhooks/'.$s->id), 'secret' => $s->webhook_secret]);
    }

    // ---- Packages -----------------------------------------------------------------------------------

    public function packages(): JsonResponse
    {
        return ApiResponse::ok(HostingPackage::query()->orderBy('created_at')->get()->map(fn (HostingPackage $p) => [
            'id' => $p->id, 'plan_id' => $p->plan_id, 'plan' => ($pl = DB::table('plans as pl')->join('products as pr', 'pr.id', '=', 'pl.product_id')->where('pl.id', $p->plan_id)->first(['pr.name as product', 'pl.name'])) ? "{$pl->product} — {$pl->name}" : null,
            'panel' => $p->panel, 'package_name' => $p->package_name, 'reseller' => $p->reseller, 'limits' => $p->limits, 'server_ids' => $p->server_ids, 'active' => $p->active,
            'accounts' => HostingAccount::query()->where('hosting_package_id', $p->id)->whereNotIn('status', ['terminated', 'failed'])->count(),
        ])->all(), ['plans' => DB::table('plans as pl')->join('products as pr', 'pr.id', '=', 'pl.product_id')->where('pr.kind', 'hosting')->where('pl.status', 'active')
            ->orderBy('pr.name')->orderBy('pl.name')->get(['pl.id', DB::raw("pr.name || ' — ' || pl.name as name")])->all()]);
    }

    public function storePackage(Request $request, ?string $package = null): JsonResponse
    {
        $limitRules = [];
        $keys = ['disk_mb', 'bandwidth_mb', 'databases', 'ftp_accounts', 'email_accounts', 'addon_domains', 'max_accounts'];
        foreach ($keys as $k) {
            $limitRules['limits.'.$k] = ['nullable', 'integer', 'min:0', 'max:100000000'];
            $limitRules['limit_'.$k] = ['nullable', 'integer', 'min:0', 'max:100000000'];
        }
        // Forms may send flat limit_<name> fields instead of a limits object.
        if (! $request->has('limits') && collect($keys)->contains(fn ($k) => $request->has('limit_'.$k))) {
            $request->merge(['limits' => collect($keys)->mapWithKeys(fn ($k) => [$k => $request->input('limit_'.$k)])->all()]);
        }
        $data = $request->validate([
            'plan_id' => [$package ? 'sometimes' : 'required', 'string', 'size:26', Rule::exists('plans', 'id')],
            'panel' => [$package ? 'sometimes' : 'required', Rule::in(['cpanel', 'plesk', 'directadmin'])],
            'package_name' => [$package ? 'sometimes' : 'required', ...array_slice(HostingRules::packageName(), 1)],
            'reseller' => ['sometimes', 'boolean'], 'limits' => ['sometimes', 'array'], 'server_ids' => ['nullable', 'array'], 'server_ids.*' => ['string', Rule::exists('hosting_servers', 'id')],
            'active' => ['sometimes', 'boolean'],
        ] + $limitRules);
        $p = $package ? HostingPackage::query()->findOrFail($package) : new HostingPackage(['limits' => [], 'active' => true, 'reseller' => false]);
        if (isset($data['limits'])) {
            $data['limits'] = array_map(fn ($v) => $v === null ? null : (int) $v, array_intersect_key($data['limits'], array_flip(['disk_mb', 'bandwidth_mb', 'databases', 'ftp_accounts', 'email_accounts', 'addon_domains', 'max_accounts'])));
        }
        $p->forceFill(array_filter($data, fn ($k) => ! str_starts_with((string) $k, 'limit_'), ARRAY_FILTER_USE_KEY))->save();
        $this->audit->record($package ? 'hosting.package_updated' : 'hosting.package_created', $p);

        return $package ? ApiResponse::ok(['id' => $p->id]) : ApiResponse::created(['id' => $p->id]);
    }

    // ---- Accounts -----------------------------------------------------------------------------------

    public function accounts(Request $request): JsonResponse
    {
        $q = HostingAccount::query()->whereNotNull('hosting_server_id')
            ->when($request->query('status'), fn ($w, $s) => $w->whereIn('status', explode(',', (string) $s)))
            ->when($request->query('server'), fn ($w, $s) => $w->where('hosting_server_id', $s))
            ->when(trim((string) $request->query('q')), fn ($w, $t) => $w->where(fn ($x) => $x->where('primary_domain', 'ilike', ListQuery::like($t))->orWhere('panel_username', 'ilike', ListQuery::like($t))))
            ->orderByDesc('created_at');

        return ApiResponse::ok($q->paginate(ListQuery::perPage($request))->through(fn (HostingAccount $a) => $this->reader->account($a, true) + [
            'organization' => DB::table('organizations')->where('id', $a->organization_id)->value('name'),
        ]));
    }

    public function account(string $account): JsonResponse
    {
        $a = HostingAccount::query()->findOrFail($account);

        return ApiResponse::ok($this->reader->account($a, true) + [
            'organization' => DB::table('organizations')->where('id', $a->organization_id)->first(['id', 'name']),
            'parent_account_id' => $a->parent_account_id, 'contact_email' => $a->contact_email,
            'operations' => HostingOperation::query()->where('hosting_account_id', $a->id)->orderByDesc('created_at')->limit(50)->get()->map(fn ($o) => $this->reader->operation($o, true)),
            'jobs' => $a->service_id ? ProvisioningJob::query()->where('service_id', $a->service_id)->orderByDesc('created_at')->limit(20)->get(['id', 'action', 'status', 'error', 'request', 'response', 'created_at']) : [],
            'migrations' => HostingMigration::query()->where('hosting_account_id', $a->id)->orderByDesc('created_at')->get(),
        ]);
    }

    public function accountAction(Request $request, string $account, string $action): JsonResponse
    {
        $a = HostingAccount::query()->findOrFail($account);
        $staff = $this->staff($request);
        if (! $a->managed()) {
            throw ApiException::make('hosting.unmanaged', 'This account is not on a panel server.', 409);
        }
        $server = HostingServer::query()->findOrFail($a->hosting_server_id);
        $params = [];
        $secrets = [];
        switch ($action) {
            case 'suspend':
            case 'unsuspend':
                $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:300']]);
                $params = ['reason' => $data['reason']];
                break;
            case 'terminate':
                $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:300'], 'confirm' => ['accepted'], 'username' => ['required', 'in:'.$a->panel_username]],
                    ['confirm.accepted' => 'Confirm that the account and its data will be deleted at the panel.', 'username.in' => 'Type the panel username to confirm.']);
                $params = ['reason' => $data['reason']];
                // A staff-confirmed terminate job from billing is completed by this operation.
                $job = $a->service_id ? ProvisioningJob::query()->where(['service_id' => $a->service_id, 'action' => 'terminate'])->where('status', 'queued')->first() : null;
                if ($job) {
                    $params['provisioning_job_id'] = $job->id;
                    $job->forceFill(['status' => 'running', 'started_at' => now(), 'response' => ['mode' => 'automated', 'confirmed_by' => $staff->id]])->save();
                }
                break;
            case 'sync':
                break;
            case 'change_package':
                $data = $request->validate(['package' => HostingRules::packageName()]);
                $params = ['package' => $data['package']];
                break;
            case 'set_limits':
                $data = $request->validate(['limits' => ['required', 'array'], 'limits.*' => ['nullable', 'integer', 'min:0']]);
                $params = ['limits' => array_intersect_key($data['limits'], array_flip(['disk_mb', 'bandwidth_mb', 'databases', 'ftp_accounts', 'email_accounts', 'addon_domains']))];
                break;
            default:
                throw ApiException::make('hosting.action', 'Unknown action.', 404);
        }
        if (in_array($action, ['suspend', 'unsuspend', 'terminate'], true)) {
            $allowed = ['suspend' => ['active'], 'unsuspend' => ['suspended'], 'terminate' => ['active', 'suspended']][$action];
            if (! in_array($a->status, $allowed, true)) {
                throw ApiException::make('hosting.state', "The account is {$a->status}.", 409);
            }
        }
        $op = $this->ops->enqueue($server, $a, $action, $params, $secrets, "staff:{$a->id}:{$action}:".Str::ulid(), $staff);
        $this->audit->record('hosting.account_'.$action, $a, null, $params);

        return ApiResponse::accepted($this->reader->operation($op, true));
    }

    /** Link an account that already exists on a panel to one of our services (verified at the panel). */
    public function link(Request $request): JsonResponse
    {
        $data = $request->validate(['service_id' => ['required', 'string', 'size:26', Rule::exists('services', 'id')], 'hosting_server_id' => ['required', 'string', Rule::exists('hosting_servers', 'id')],
            'username' => ['required', 'string', 'regex:/^[a-z][a-z0-9_.-]{0,31}$/'], 'domain' => HostingRules::domain(), 'panel_ref' => ['nullable', 'string', 'max:120']]);
        $server = HostingServer::query()->findOrFail($data['hosting_server_id']);
        $existing = HostingAccount::query()->where('service_id', $data['service_id'])->first();
        if ($existing && ! in_array($existing->status, ['unmanaged', 'failed', 'terminated'], true)) {
            throw ApiException::make('hosting.linked', 'This service already has a managed hosting account.', 409);
        }
        $service = DB::table('services')->where('id', $data['service_id'])->first(['organization_id']);
        $a = $existing ?? new HostingAccount(['service_id' => $data['service_id']]);
        $a->forceFill(['organization_id' => $service->organization_id, 'hosting_server_id' => $server->id, 'panel' => $server->panel, 'status' => 'pending',
            'panel_username' => $data['username'], 'primary_domain' => strtolower($data['domain']), 'server_ref' => $data['panel_ref'] ?? null, 'status_message' => null])->save();
        $op = $this->ops->enqueue($server, $a, 'sync', ['trigger' => 'link'], [], "link:{$a->id}:".Str::ulid(), $this->staff($request));
        $this->audit->record('hosting.account_linked', $a);

        return ApiResponse::accepted(['account_id' => $a->id, 'operation' => $this->reader->operation($op, true)]);
    }

    // ---- Operations ---------------------------------------------------------------------------------

    public function operations(Request $request): JsonResponse
    {
        $q = HostingOperation::query()->when($request->query('status'), fn ($w, $s) => $w->whereIn('status', explode(',', (string) $s)))
            ->when($request->query('server'), fn ($w, $s) => $w->where('hosting_server_id', $s))->orderByDesc('created_at');

        return ApiResponse::ok($q->paginate(ListQuery::perPage($request))->through(fn (HostingOperation $o) => $this->reader->operation($o, true) + [
            'account' => $o->hosting_account_id ? DB::table('hosting_accounts')->where('id', $o->hosting_account_id)->value('primary_domain') : ($o->params['domain'] ?? null),
        ]), ['counts' => HostingOperation::query()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')]);
    }

    public function operation(string $operation): JsonResponse
    {
        $o = HostingOperation::query()->findOrFail($operation);

        return ApiResponse::ok($this->reader->operation($o, true) + ['logs' => DB::table('hosting_operation_logs')->where('hosting_operation_id', $o->id)->orderBy('created_at')
            ->get(['attempt', 'method', 'url', 'status_code', 'duration_ms', 'request_excerpt', 'response_excerpt', 'error', 'created_at'])
            ->map(fn ($l) => (array) $l + ['at' => $this->time->iso(CarbonImmutable::parse((string) $l->created_at))])]);
    }

    public function retryOperation(Request $request, string $operation): JsonResponse
    {
        $o = HostingOperation::query()->findOrFail($operation);
        // A failed create for an order goes back through order fulfilment, so the order item, the
        // service and the hosting account all move forward together.
        if ($o->action === 'create' && $o->hosting_account_id && in_array($o->status, ['failed', 'dead'], true)) {
            $serviceId = HostingAccount::query()->whereKey($o->hosting_account_id)->value('service_id');
            $itemId = $serviceId ? DB::table('order_item_services')->where('service_id', $serviceId)->value('order_item_id') : null;
            $item = $itemId ? OrderItem::query()->find($itemId) : null;
            if ($item && $item->status === 'failed') {
                app(Fulfilment::class)->retryItem($item, $this->staff($request));
                $this->audit->record('hosting.operation_retried', $o);
                $new = HostingOperation::query()->where(['hosting_account_id' => $o->hosting_account_id, 'action' => 'create'])->orderByDesc('created_at')->first() ?? $o;

                return ApiResponse::accepted($this->reader->operation($new, true));
            }
        }
        try {
            $o = $this->ops->retry($o);
        } catch (PanelException $e) {
            throw ApiException::make('hosting.retry', $e->getMessage(), 409);
        }
        $this->audit->record('hosting.operation_retried', $o);

        return ApiResponse::accepted($this->reader->operation($o, true));
    }

    public function cancelOperation(Request $request, string $operation): JsonResponse
    {
        $o = HostingOperation::query()->findOrFail($operation);
        if (! in_array($o->status, ['queued', 'retrying'], true)) {
            throw ApiException::make('hosting.cancel', 'Only waiting operations can be cancelled.', 409);
        }
        $o->forceFill(['status' => 'cancelled', 'secrets' => null, 'finished_at' => now(), 'error' => 'Cancelled by '.$this->staff($request)->name])->save();
        if ($o->action === 'create' && $o->hosting_account_id) {
            HostingAccount::query()->whereKey($o->hosting_account_id)->where('status', 'provisioning')->update(['status' => 'failed', 'status_message' => 'Creation cancelled by staff.', 'updated_at' => now()]);
        }
        $this->audit->record('hosting.operation_cancelled', $o);

        return ApiResponse::ok($this->reader->operation($o, true));
    }

    // ---- Migrations and webhooks --------------------------------------------------------------------

    public function migrate(Request $request, string $account, HostingMigrations $migrations): JsonResponse
    {
        $data = $request->validate(['to_server_id' => ['required', 'string', Rule::exists('hosting_servers', 'id')]]);
        $m = $migrations->plan(HostingAccount::query()->findOrFail($account), HostingServer::query()->findOrFail($data['to_server_id']), $this->staff($request));
        $this->audit->record('hosting.migration_started', $m);

        return ApiResponse::created($m->toArray());
    }

    public function migrationStep(Request $request, string $migration, string $step, HostingMigrations $migrations): JsonResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'min:5', 'max:500'], 'confirm' => ['accepted']]);
        $m = $migrations->confirm(HostingMigration::query()->findOrFail($migration), $step, $this->staff($request), $data['note']);
        $this->audit->record('hosting.migration_'.$step, $m);

        return ApiResponse::ok($m->toArray());
    }

    public function migrations(): JsonResponse
    {
        return ApiResponse::ok(HostingMigration::query()->orderByDesc('created_at')->limit(100)->get()->map(fn (HostingMigration $m) => $m->toArray() + [
            'domain' => DB::table('hosting_accounts')->where('id', $m->hosting_account_id)->value('primary_domain'),
            'from' => DB::table('hosting_servers')->where('id', $m->from_server_id)->value('name'), 'to' => DB::table('hosting_servers')->where('id', $m->to_server_id)->value('name'),
        ])->all());
    }

    public function webhookEvents(): JsonResponse
    {
        return ApiResponse::ok(HostingWebhookEvent::query()->orderByDesc('received_at')->limit(100)->get()->map(fn (HostingWebhookEvent $e) => [
            'id' => $e->id, 'server' => DB::table('hosting_servers')->where('id', $e->hosting_server_id)->value('name'), 'type' => $e->type, 'username' => $e->username,
            'status' => $e->status, 'result' => $e->result, 'received_at' => $this->time->iso($e->received_at),
        ])->all());
    }

    /** @return array<string, mixed> */
    private function server(HostingServer $s): array
    {
        return ['id' => $s->id, 'name' => $s->name, 'panel' => $s->panel, 'hostname' => $s->hostname, 'port' => $s->port, 'username' => $s->username, 'verify_tls' => $s->verify_tls,
            'location_id' => $s->location_id, 'shared_ip' => $s->shared_ip, 'nameservers' => $s->nameservers ?? [], 'max_accounts' => $s->max_accounts, 'status' => $s->status,
            'panel_info' => $s->panel_info, 'last_checked_at' => $s->last_checked_at ? $this->time->iso($s->last_checked_at) : null, 'last_check_ok' => $s->last_check_ok,
            'last_check_message' => $s->last_check_message, 'has_credentials' => $s->credentials !== '',
            'accounts' => HostingAccount::query()->where('hosting_server_id', $s->id)->whereNotIn('status', ['terminated', 'failed'])->count(),
            'capabilities' => PanelFactory::for($s)->capabilities(),
            'operations_failing' => HostingOperation::query()->where('hosting_server_id', $s->id)->whereIn('status', ['retrying', 'dead', 'failed'])->where('created_at', '>', now()->subDay())->count()];
    }

    /** @return array<string, mixed> */
    private function validateServer(Request $request, ?HostingServer $s): array
    {
        $req = $s ? 'sometimes' : 'required';
        $data = $request->validate([
            'name' => [$req, 'string', 'max:120'], 'panel' => [$s ? 'prohibited' : 'required', Rule::in(['cpanel', 'plesk', 'directadmin'])],
            'hostname' => [$req, 'string', 'max:253', 'regex:/^(([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}|\d{1,3}(\.\d{1,3}){3})$/i',
                Rule::unique('hosting_servers', 'hostname')->where('port', (int) $request->input('port', $s->port ?? HostingServers::DEFAULT_PORTS[$request->input('panel')] ?? 0))->ignore($s?->id)],
            'port' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:65535'], 'username' => [$req, 'string', 'max:64', 'regex:/^[A-Za-z0-9_.@-]+$/'],
            'credentials' => [$s ? 'nullable' : 'required', 'string', 'min:8', 'max:2000'], 'verify_tls' => ['sometimes', 'boolean'],
            'location_id' => ['nullable', 'string', Rule::exists('locations', 'id')], 'shared_ip' => ['nullable', 'ip'], 'nameservers' => ['nullable', 'array', 'max:4'],
            'nameservers.*' => ['string', 'max:253', 'regex:/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i'], 'max_accounts' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ]);
        if (! $s && empty($data['port'])) {
            $data['port'] = HostingServers::DEFAULT_PORTS[$data['panel']];
        } elseif ($s && array_key_exists('port', $data) && empty($data['port'])) {
            unset($data['port']);
        }
        if (isset($data['hostname'])) {
            $data['hostname'] = strtolower($data['hostname']);
        }
        if (($data['verify_tls'] ?? true) === false && ! (bool) config('nelsis.hosting.allow_insecure_tls')) {
            throw ApiException::make('hosting.insecure_tls', 'TLS verification cannot be turned off here (HOSTING_ALLOW_INSECURE_TLS is off). Install a valid certificate on the panel.', 422);
        }

        return $data;
    }

    private function staff(Request $request): StaffUser
    {
        /** @var StaffUser $s */
        $s = $request->user();

        return $s;
    }
}

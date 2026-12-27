<?php

declare(strict_types=1);

namespace App\Modules\Compute\Http\Controllers;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\Companies\Services\OrganizationContext;
use App\Modules\Compute\Models\ComputeOperation;
use App\Modules\Compute\Providers\ComputeException;
use App\Modules\Compute\Providers\ComputeFactory;
use App\Modules\Compute\Providers\ProviderHttp;
use App\Modules\Compute\Providers\ServerRef;
use App\Modules\Compute\Services\ComputeAgent;
use App\Modules\Compute\Services\ComputeOperations;
use App\Modules\Compute\Services\ComputeReader;
use App\Modules\Compute\Services\ComputeRules;
use App\Modules\Compute\Services\ComputeSecrets;
use App\Modules\Compute\Services\ComputeValidation;
use App\Modules\Compute\Services\ServerStateMachine;
use App\Modules\Identity\Models\User;
use App\Modules\Providers\Models\ProviderAccount;
use App\Modules\Servers\Models\Server;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * The customer server dashboard: /organizations/{organization}/servers/{server}/...
 * A server of another organization is a 404, never a 403. Reads need services.view, changes need
 * services.manage plus an Idempotency-Key. Changes are queued operations (202); nothing here accepts a
 * command to run on a host, a provider id, or a credential. Termination and resizing are not here: they
 * follow the cancellation and plan-change flows and staff confirmation.
 */
final class PortalComputeController
{
    public function __construct(private readonly ComputeOperations $ops, private readonly ComputeReader $reader, private readonly ServerStateMachine $machine) {}

    public function index(Request $request): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('services.view');
        $rows = Server::query()->where('organization_id', $ctx->organization->id)->where('managed', true)->whereNot('status', 'terminated')->orderBy('hostname')->get();

        return ApiResponse::ok($rows->map(fn (Server $s) => $this->reader->server($s))->all());
    }

    public function show(Request $request, string $organization, string $server): JsonResponse
    {
        [$ctx, $s] = $this->server($request, $server, 'services.view');

        return ApiResponse::ok($this->reader->server($s) + ['can_manage' => $ctx->can('services.manage')]);
    }

    public function operations(Request $request, string $organization, string $server): JsonResponse
    {
        [, $s] = $this->server($request, $server, 'services.view');

        return ApiResponse::ok(DB::table('compute_operations')->where('server_id', $s->id)->orderByDesc('created_at')->limit(50)->pluck('id')
            ->map(fn ($id) => $this->reader->operation(ComputeOperation::query()->findOrFail($id)))->all());
    }

    public function events(Request $request, string $organization, string $server): JsonResponse
    {
        [, $s] = $this->server($request, $server, 'services.view');
        $rows = DB::table('server_events')->where('server_id', $s->id)->whereIn('type', ['status_changed', 'operation_queued', 'operation_succeeded', 'operation_failed', 'operation_cancelled', 'password_revealed', 'console_opened'])
            ->orderByDesc('created_at')->limit(100)->get();

        return ApiResponse::ok($rows->map(fn ($e) => $this->reader->event($e))->all());
    }

    /** Plan-specific choices for the order form: images and the organisation's SSH keys. */
    public function options(Request $request): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('services.view');

        return ApiResponse::ok($this->planOptions((string) $request->query('plan_id', '')) + ['ssh_keys' => $this->keys($ctx->organization->id)]);
    }

    /** The same choices without anything private, for the order wizard before sign-in. */
    public function planOptionsPublic(string $plan): JsonResponse
    {
        return ApiResponse::ok($this->planOptions($plan))->header('Cache-Control', 'public, max-age=60');
    }

    /** @return array<string, mixed> */
    private function planOptions(string $planId): array
    {
        $profile = preg_match('/^[0-9a-z]{26}$/', $planId) ? DB::table('compute_profiles')->where(['plan_id' => $planId, 'active' => true])->orderBy('created_at')->first() : null;
        if (! $profile || $profile->kind === 'dedicated') {
            throw ApiException::make('compute.no_profile', 'This plan is not a server plan.', 404);
        }
        $spec = (array) json_decode((string) $profile->spec, true);
        $os = DB::table('os_templates')->where(['provider_account_id' => $profile->provider_account_id, 'active' => true])
            ->when($profile->kind === 'gpu', fn ($q) => $q->whereIn('kind', ['gpu_driver', 'base']))->when($profile->kind !== 'gpu', fn ($q) => $q->where('kind', '!=', 'gpu_driver'))
            ->orderBy('sort')->orderBy('name')->get(['id', 'name', 'family', 'version', 'kind', 'driver_version', 'cuda_version', 'gpu_vendor', 'min_disk_gb']);
        $gpu = $profile->kind === 'gpu' ? DB::table('gpu_models')->where('id', $spec['gpu_model_id'] ?? '')->first(['name', 'vendor', 'memory_gb']) : null;

        return ['kind' => $profile->kind, 'specs' => ['vcpu' => $spec['vcpu'] ?? null, 'ram_mb' => $spec['ram_mb'] ?? null, 'disk_gb' => $spec['disk_gb'] ?? null, 'bandwidth_gb' => $spec['bandwidth_gb'] ?? null],
            'gpu' => $gpu ? ['model' => $gpu->name, 'vendor' => $gpu->vendor, 'vram_gb' => (int) $gpu->memory_gb, 'count' => (int) ($spec['gpu_count'] ?? 1)] : null,
            'os_templates' => $os->map(fn ($o) => (array) $o)->all()];
    }

    // ---- changes -------------------------------------------------------------------------------------

    public function action(Request $request, string $organization, string $server, string $action): JsonResponse
    {
        [$ctx, $s] = $this->server($request, $server, 'services.manage');
        if (! in_array($action, ['start', 'stop', 'force_stop', 'reboot', 'hard_reboot', 'rescue_on', 'rescue_off', 'auto_backup_on', 'auto_backup_off'], true)) {
            throw ApiException::make('compute.unknown_action', 'Unknown action.', 404);
        }

        return $this->queued($request, $s, $action, []);
    }

    /** Images this server can be reinstalled with: its provider's active images that fit its disk (GPU driver images only for GPU servers). */
    public function reinstallImages(Request $request, string $organization, string $server): JsonResponse
    {
        [, $s] = $this->server($request, $server, 'services.view');
        $os = DB::table('os_templates')->where(['provider_account_id' => $s->provider_account_id, 'active' => true])
            ->when($s->kind === 'gpu', fn ($q) => $q->whereIn('kind', ['gpu_driver', 'base']), fn ($q) => $q->where('kind', '!=', 'gpu_driver'))
            ->where(fn ($q) => $q->whereNull('min_disk_gb')->orWhere('min_disk_gb', '<=', (int) $s->disk_gb))
            ->orderBy('sort')->orderBy('name')->get(['id', 'name', 'family', 'version', 'kind', 'driver_version', 'cuda_version', 'gpu_vendor', 'min_disk_gb']);

        return ApiResponse::ok(['os_templates' => $os->map(fn ($o) => (array) $o)->all()]);
    }

    public function reinstall(Request $request, string $organization, string $server): JsonResponse
    {
        [$ctx, $s] = $this->server($request, $server, 'services.manage');
        $d = $request->validate(['os_template_id' => ['required', 'string', 'size:26'], 'confirm_hostname' => ['required', 'string', 'max:253'], 'ssh_key_ids' => ['nullable', 'array', 'max:10'], 'ssh_key_ids.*' => ['string', 'size:26']]);
        ComputeRules::assertConfirmed($s, 'reinstall', $d['confirm_hostname']);
        $os = DB::table('os_templates')->where(['id' => $d['os_template_id'], 'active' => true, 'provider_account_id' => $s->provider_account_id])->first();
        if (! $os || ($os->kind === 'gpu_driver') !== ($s->kind === 'gpu' && $os->kind === 'gpu_driver')) {
            throw ApiException::make('compute.os', 'Choose an operating system from the list for this server.', 422);
        }
        if ($os->min_disk_gb !== null && $s->disk_gb < (int) $os->min_disk_gb) {
            throw ApiException::make('compute.os_disk', 'This server\'s disk is too small for that image.', 422);
        }
        $params = ['os_template_id' => $os->id];
        if (array_key_exists('ssh_key_ids', $d) && $d['ssh_key_ids'] !== null) {
            $ids = $this->ownKeys($ctx->organization->id, (array) $d['ssh_key_ids']);
            $params['ssh_key_ids'] = $ids;
        }

        return $this->queued($request, $s, 'reinstall', $params);
    }

    public function snapshots(Request $request, string $organization, string $server): JsonResponse
    {
        [, $s] = $this->server($request, $server, 'services.view');

        return ApiResponse::ok($this->images($s, 'snapshot'));
    }

    public function backups(Request $request, string $organization, string $server): JsonResponse
    {
        [, $s] = $this->server($request, $server, 'services.view');
        $rows = $this->images($s, 'backup');
        $live = [];
        if ((ComputeReader::caps($s)['backup_restore'] ?? false) && ! (ComputeReader::caps($s)['backup'] ?? false) && $s->status !== 'terminated') {
            try {
                $account = ProviderAccount::query()->with('provider')->findOrFail($s->provider_account_id);
                $live = array_map(fn ($b) => ['id' => 'provider:'.$b['ref'], 'name' => $b['name'], 'status' => 'ready', 'size_gb' => $b['size_gb'], 'created_at' => $b['created_at'], 'automatic' => true],
                    ComputeFactory::for($account)->backups(ServerRef::of($s)));
            } catch (ComputeException) {
                $live = [];
            }
        }

        return ApiResponse::ok(array_merge($rows, $live));
    }

    public function createImage(Request $request, string $organization, string $server, string $kind): JsonResponse
    {
        [$ctx, $s] = $this->server($request, $server, 'services.manage');
        $d = $request->validate(['name' => ['required', 'string', 'regex:/^[A-Za-z][A-Za-z0-9_-]{0,39}$/']]);
        $action = $kind === 'backups' ? 'backup_create' : 'snapshot_create';
        $type = $kind === 'backups' ? 'backup' : 'snapshot';
        $profile = $s->compute_profile_id ? (array) json_decode((string) DB::table('compute_profiles')->where('id', $s->compute_profile_id)->value('spec'), true) : [];
        $max = (int) ($profile['max_'.$type.'s'] ?? 3);
        if (DB::table('compute_snapshots')->where(['server_id' => $s->id, 'kind' => $type])->whereIn('status', ['creating', 'ready'])->count() >= $max) {
            throw ApiException::make('compute.limit', "You can keep {$max} {$type}s. Delete one first.", 409);
        }
        $id = strtolower((string) Str::ulid());
        $feature = ComputeRules::FEATURE[$action];
        if (! (ComputeReader::caps($s)[$feature] ?? false)) {
            throw ApiException::make('unsupported', 'This operation is not available for this server\'s provider.', 422);
        }
        $created = false;
        try {
            return DB::transaction(function () use ($request, $s, $d, $type, $action, $id, &$created) {
                if (DB::table('compute_snapshots')->where(['server_id' => $s->id, 'name' => $d['name']])->where('status', '<>', 'deleted')->exists()) {
                    throw ApiException::make('compute.name_taken', 'You already have one with that name.', 409);
                }
                DB::table('compute_snapshots')->insert(['id' => $id, 'server_id' => $s->id, 'kind' => $type, 'name' => $d['name'], 'status' => 'creating', 'created_by_type' => $request->user()?->getMorphClass(),
                    'created_by_id' => $request->user()?->getKey(), 'created_at' => now(), 'updated_at' => now()]);
                $created = true;

                return $this->queued($request, $s, $action, ['snapshot_id' => $id, 'name' => $d['name']]);
            });
        } catch (\Throwable $e) {
            throw $e;
        }
    }

    public function imageAction(Request $request, string $organization, string $server, string $kind, string $image, string $do): JsonResponse
    {
        [, $s] = $this->server($request, $server, 'services.manage');
        $type = $kind === 'backups' ? 'backup' : 'snapshot';
        $action = "{$type}_{$do}";
        if (! in_array($do, ['delete', 'restore'], true)) {
            throw ApiException::make('compute.unknown_action', 'Unknown action.', 404);
        }
        $params = [];
        if (str_starts_with($image, 'provider:')) { // a backup the provider keeps by itself
            $ref = substr($image, 9);
            $account = ProviderAccount::query()->with('provider')->findOrFail($s->provider_account_id);
            $known = collect(ComputeFactory::for($account)->backups(ServerRef::of($s)))->contains(fn ($b) => $b['ref'] === $ref);
            if ($do !== 'restore' || ! $known) {
                throw ApiException::make('compute.not_found', 'Backup not found.', 404);
            }
            $params = ['backup_ref' => $ref, 'snapshot_ref' => $ref];
        } else {
            $row = DB::table('compute_snapshots')->where(['id' => $image, 'server_id' => $s->id, 'kind' => $type])->where('status', 'ready')->first() ?? throw ApiException::make('compute.not_found', 'Not found.', 404);
            $params = ['snapshot_id' => $row->id, 'snapshot_ref' => $row->provider_ref, 'backup_ref' => $row->provider_ref, 'name' => $row->name];
        }
        if ($do === 'restore') {
            ComputeRules::assertConfirmed($s, $action, (string) $request->input('confirm_hostname'));
        }
        $res = $this->queued($request, $s, $action, $params);
        if ($do === 'delete' && isset($params['snapshot_id'])) {
            DB::table('compute_snapshots')->where('id', $params['snapshot_id'])->update(['status' => 'deleting', 'updated_at' => now()]);
        }

        return $res;
    }

    public function firewall(Request $request, string $organization, string $server): JsonResponse
    {
        [, $s] = $this->server($request, $server, 'services.view');
        $fw = $s->firewall_id ? DB::table('compute_firewalls')->where('id', $s->firewall_id)->first() : null;

        return ApiResponse::ok(['supported' => (ComputeReader::caps($s)['firewall'] ?? false), 'rules' => $fw ? json_decode((string) $fw->rules, true) : []]);
    }

    public function setFirewall(Request $request, string $organization, string $server): JsonResponse
    {
        [$ctx, $s] = $this->server($request, $server, 'services.manage');
        $d = $request->validate(['rules' => ['present', 'array', 'max:50'], 'rules.*.protocol' => ['required', Rule::in(['tcp', 'udp', 'icmp'])],
            'rules.*.port' => ['nullable', 'string', 'regex:/^(\d{1,5})(-\d{1,5})?$/'], 'rules.*.cidrs' => ['required', 'array', 'min:1', 'max:20'], 'rules.*.cidrs.*' => ['required', 'string', 'max:49'],
            'rules.*.description' => ['nullable', 'string', 'max:60']]);
        $rules = [];
        foreach ($d['rules'] as $r) {
            if ($r['protocol'] !== 'icmp') {
                if (empty($r['port'])) {
                    throw ApiException::make('compute.firewall', 'TCP and UDP rules need a port or range.', 422);
                }
                [$lo, $hi] = array_map('intval', array_pad(explode('-', $r['port']), 2, null)) + [0, 0];
                $hi = $hi ?: $lo;
                if ($lo < 1 || $hi > 65535 || $lo > $hi) {
                    throw ApiException::make('compute.firewall', 'Ports must be between 1 and 65535.', 422);
                }
            }
            foreach ($r['cidrs'] as $c) {
                if (! self::cidr($c)) {
                    throw ApiException::make('compute.firewall', "{$c} is not a valid address or network.", 422);
                }
            }
            $rules[] = ['protocol' => $r['protocol'], 'port' => $r['protocol'] === 'icmp' ? null : $r['port'], 'cidrs' => array_values($r['cidrs']), 'description' => $r['description'] ?? null];
        }
        $fwId = $s->firewall_id ?? strtolower((string) Str::ulid());
        DB::table('compute_firewalls')->updateOrInsert(['id' => $fwId], ['organization_id' => $s->organization_id, 'name' => 'server-'.$s->id, 'rules' => json_encode($rules), 'created_at' => now(), 'updated_at' => now()]);

        return $this->queued($request, $s, 'firewall', ['rules' => $rules, 'firewall_id' => $fwId, 'firewall_ref' => ($s->provider_info ?? [])['firewall_ref'] ?? null, 'server_id' => $s->id]);
    }

    public function setRdns(Request $request, string $organization, string $server): JsonResponse
    {
        [, $s] = $this->server($request, $server, 'services.manage');
        $d = $request->validate(['ip' => ['required', 'ip'], 'ptr' => ['present', 'nullable', 'string', 'max:253', 'regex:/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/i']]);
        if (! DB::table('server_ip_addresses')->where(['server_id' => $s->id, 'address' => $d['ip']])->exists()) {
            throw ApiException::make('compute.not_found', 'That address does not belong to this server.', 404);
        }

        return $this->queued($request, $s, 'rdns', ['ip' => $d['ip'], 'ptr' => strtolower((string) ($d['ptr'] ?? ''))]);
    }

    // ---- reads that go to the provider or the stored samples ----------------------------------------

    public function metrics(Request $request, string $organization, string $server): JsonResponse
    {
        [, $s] = $this->server($request, $server, 'services.view');
        $hours = ['1h' => 1, '6h' => 6, '24h' => 24, '7d' => 168][(string) $request->query('range', '24h')] ?? 24;
        $since = now()->subHours($hours);
        $rows = DB::table('compute_usage_samples')->where('server_id', $s->id)->where('sampled_at', '>=', $since)->orderBy('sampled_at')->limit(2000)
            ->get(['sampled_at', 'source', 'interval_seconds', 'cpu_pct', 'mem_used_mb', 'mem_total_mb', 'disk_used_gb', 'disk_read_bytes', 'disk_write_bytes', 'net_in_bytes', 'net_out_bytes']);
        $gpu = DB::table('gpu_usage_samples')->where('server_id', $s->id)->where('sampled_at', '>=', $since)->orderBy('sampled_at')->limit(2000)
            ->get(['gpu_index', 'sampled_at', 'utilization_pct', 'vram_used_mb', 'vram_total_mb', 'temperature_c', 'power_w']);

        return ApiResponse::ok(['samples' => $rows->map(fn ($r) => (array) $r)->all(), 'gpu' => $gpu->map(fn ($r) => (array) $r)->all()],
            ['range' => $request->query('range', '24h'), 'sources' => $rows->pluck('source')->unique()->values()->all(), 'agent_connected' => $s->agent_seen_at !== null && $s->agent_seen_at->gt(now()->subSeconds((int) config('nelsis.compute.agent_tolerance', 300)))]);
    }

    public function bandwidth(Request $request, string $organization, string $server): JsonResponse
    {
        [, $s] = $this->server($request, $server, 'services.view');
        $days = DB::table('compute_usage_samples')->where('server_id', $s->id)->where('sampled_at', '>=', now()->startOfMonth())->selectRaw("date_trunc('day', sampled_at) as day, sum(net_in_bytes) as inb, sum(net_out_bytes) as outb")
            ->groupBy('day')->orderBy('day')->get();
        $t = (array) (($s->provider_info ?? [])['traffic'] ?? []);

        return ApiResponse::ok(['limit_gb' => $s->bandwidth_limit_gb, 'month' => $t['month'] ?? now()->format('Y-m'), 'provider_in_bytes' => $t['in'] ?? null, 'provider_out_bytes' => $t['out'] ?? null,
            'daily' => $days->map(fn ($d) => ['day' => substr((string) $d->day, 0, 10), 'in_bytes' => (int) $d->inb, 'out_bytes' => (int) $d->outb])->all()]);
    }

    public function console(Request $request, string $organization, string $server): JsonResponse
    {
        [, $s] = $this->server($request, $server, 'services.manage');
        if (! (ComputeReader::caps($s)['console'] ?? false) || ! in_array($s->status, ['active', 'rescue'], true)) {
            throw ApiException::make('unsupported', 'Console access is not available for this server.', 422);
        }
        $account = ProviderAccount::query()->with('provider')->findOrFail($s->provider_account_id);
        ProviderHttp::$quiet = true;
        try {
            $c = ComputeFactory::for($account)->console(ServerRef::of($s));
        } catch (ComputeException $e) {
            throw ApiException::make('compute.provider', $e->kind === 'permanent' ? $e->getMessage() : 'The provider could not open a console right now. Try again shortly.', 502);
        } finally {
            ProviderHttp::$quiet = false;
        }
        $this->machine->event($s, 'console_opened', null, null, null, $request->user(), [], $request->ip());

        return ApiResponse::ok($c)->header('Cache-Control', 'no-store');
    }

    public function rootPassword(Request $request, string $organization, string $server): JsonResponse
    {
        [, $s] = $this->server($request, $server, 'services.manage');
        $pw = app(ComputeSecrets::class)->reveal($s);
        if ($pw === null) {
            throw ApiException::make('compute.no_password', 'There is no password waiting. It is shown once; reinstall the server to get a new one.', 404);
        }
        $this->machine->event($s, 'password_revealed', null, null, null, $request->user(), [], $request->ip());

        return ApiResponse::ok(['username' => 'root', 'password' => $pw, 'note' => 'This is shown once. Change it after your first login.'])->header('Cache-Control', 'no-store');
    }

    public function agentToken(Request $request, string $organization, string $server): JsonResponse
    {
        [, $s] = $this->server($request, $server, 'services.manage');
        if ($request->isMethod('delete')) {
            app(ComputeAgent::class)->revoke($s);
            $this->machine->event($s, 'agent_revoked', null, null, null, $request->user(), [], $request->ip());

            return ApiResponse::noContent();
        }
        if (! in_array($s->status, ['active', 'rescue'], true)) {
            throw ApiException::make('invalid_state', 'The server must be running to connect an agent.', 409);
        }
        $token = app(ComputeAgent::class)->issueToken($s);
        $this->machine->event($s, 'agent_issued', null, null, null, $request->user(), [], $request->ip());

        return ApiResponse::ok(['token' => $token, 'endpoint' => url('/api/v1/agent/report'), 'note' => 'The token is shown once. It can only send resource figures for this server.'])->header('Cache-Control', 'no-store');
    }

    // ---- SSH keys ------------------------------------------------------------------------------------

    public function sshKeys(Request $request): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('services.view');

        return ApiResponse::ok($this->keys($ctx->organization->id));
    }

    public function addSshKey(Request $request): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('services.manage');
        $d = $request->validate(['name' => ['required', 'string', 'max:80'], 'public_key' => ['required', 'string', 'max:4096']]);
        $k = ComputeValidation::sshKey($d['public_key']) ?? throw ApiException::make('compute.ssh_key', 'That is not a valid public key. Paste the contents of your .pub file (RSA keys need at least 2048 bits).', 422);
        if (DB::table('compute_ssh_keys')->where(['organization_id' => $ctx->organization->id, 'fingerprint' => $k['fingerprint']])->exists()) {
            throw ApiException::make('compute.ssh_key_exists', 'This key is already saved.', 409);
        }
        $id = strtolower((string) Str::ulid());
        DB::table('compute_ssh_keys')->insert(['id' => $id, 'organization_id' => $ctx->organization->id, 'name' => $d['name'], 'fingerprint' => $k['fingerprint'], 'algorithm' => $k['algorithm'], 'public_key' => $k['public_key'], 'created_at' => now(), 'updated_at' => now()]);

        return ApiResponse::created(collect($this->keys($ctx->organization->id))->firstWhere('id', $id));
    }

    public function deleteSshKey(Request $request, string $organization, string $key): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('services.manage');
        $n = preg_match('/^[0-9a-z]{26}$/', $key) ? DB::table('compute_ssh_keys')->where(['id' => $key, 'organization_id' => $ctx->organization->id])->delete() : 0;
        if (! $n) {
            throw ApiException::make('compute.not_found', 'Key not found.', 404);
        }

        return ApiResponse::noContent();
    }

    // ---- helpers -------------------------------------------------------------------------------------

    /** @return array{0: OrganizationContext, 1: Server} */
    private function server(Request $request, string $id, string $permission): array
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize($permission);
        $s = preg_match('/^[0-9a-z]{26}$/', $id) ? Server::query()->where(['organization_id' => $ctx->organization->id, 'id' => $id, 'managed' => true])->first() : null;

        return [$ctx, $s ?? throw ApiException::make('compute.not_found', 'Server not found.', 404)];
    }

    /** @param array<string, mixed> $params */
    private function queued(Request $request, Server $s, string $action, array $params): JsonResponse
    {
        if (! in_array($action, ComputeRules::CUSTOMER, true)) {
            throw ApiException::make('forbidden', 'This action is not available from your account.', 403);
        }
        $key = (string) $request->header('Idempotency-Key');
        $user = $request->user();
        $op = $this->ops->enqueue($s, $action, $params, [], $key !== '' ? "portal:{$s->id}:{$action}:".hash('sha256', $key) : null, $user instanceof User ? $user : null, $request->ip());

        return ApiResponse::accepted($this->reader->operation($op));
    }

    /** @return list<array<string, mixed>> */
    private function images(Server $s, string $kind): array
    {
        return DB::table('compute_snapshots')->where(['server_id' => $s->id, 'kind' => $kind])->whereNot('status', 'deleted')->orderByDesc('created_at')->get()
            ->map(fn ($r) => ['id' => $r->id, 'name' => $r->name, 'status' => $r->status, 'size_gb' => $r->size_gb !== null ? (float) $r->size_gb : null, 'created_at' => CarbonImmutable::parse((string) $r->created_at)->toIso8601String(), 'automatic' => false])->all();
    }

    /** @return list<array<string, mixed>> */
    private function keys(string $orgId): array
    {
        return DB::table('compute_ssh_keys')->where('organization_id', $orgId)->orderBy('name')->get(['id', 'name', 'fingerprint', 'algorithm', 'created_at'])
            ->map(fn ($k) => (array) $k)->all();
    }

    /** @param list<string> $ids @return list<string> */
    private function ownKeys(string $orgId, array $ids): array
    {
        $ids = array_values(array_unique($ids));
        if ($ids && DB::table('compute_ssh_keys')->where('organization_id', $orgId)->whereIn('id', $ids)->count() !== count($ids)) {
            throw ApiException::make('compute.ssh_key', 'One of the chosen SSH keys is not in your account.', 422);
        }

        return $ids;
    }

    private static function cidr(string $c): bool
    {
        [$ip, $len] = array_pad(explode('/', $c, 2), 2, null);
        if (! filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }
        $max = str_contains($ip, ':') ? 128 : 32;

        return $len === null || (ctype_digit($len) && (int) $len <= $max);
    }
}

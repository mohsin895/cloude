<?php

declare(strict_types=1);

namespace App\Modules\Compute\Services;

use App\Core\Exceptions\ApiException;
use App\Modules\Compute\Jobs\RunComputeOperation;
use App\Modules\Compute\Models\ComputeOperation;
use App\Modules\Compute\Providers\ComputeAdapter;
use App\Modules\Compute\Providers\ComputeException;
use App\Modules\Compute\Providers\ComputeFactory;
use App\Modules\Compute\Providers\ProviderHttp;
use App\Modules\Compute\Providers\ServerRef;
use App\Modules\Compute\Providers\ServerSpec;
use App\Modules\Compute\Providers\StepContext;
use App\Modules\Orders\Services\Fulfilment;
use App\Modules\Providers\Models\ProviderAccount;
use App\Modules\Provisioning\Models\ProvisioningJob;
use App\Modules\Provisioning\Models\Service;
use App\Modules\Servers\Models\Server;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Every change at a provider is a ComputeOperation: stored first (idempotent by key), run by a queued job,
 * one step at a time, and only recorded as done once the provider's own task finished AND a fresh read of
 * the server shows the expected result.
 *
 * Stages: perform (send the step) → wait (poll its task) → confirm (read the server back). Polling and
 * provider rate limits do not use up attempts; transient errors do, with backoff; a create is never
 * re-sent without first looking the server up by name; an outcome we cannot confirm before the deadline
 * goes to staff ("ambiguous") instead of being called a success or a failure.
 */
final class ComputeOperations
{
    public function __construct(private readonly ServerStateMachine $machine, private readonly ComputeSecrets $secrets) {}

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, string>  $secretValues
     */
    public function enqueue(Server $server, string $action, array $params = [], array $secretValues = [], ?string $key = null, ?Model $actor = null, ?string $ip = null): ComputeOperation
    {
        $key ??= "{$action}:{$server->id}:".bin2hex(random_bytes(8));
        if ($existing = ComputeOperation::query()->where('idempotency_key', $key)->first()) {
            return $existing;
        }
        ComputeRules::assertHumanActor($actor, $action);
        $account = ProviderAccount::query()->with('provider')->find($server->provider_account_id) ?? throw ApiException::make('not_managed', 'This server is not managed through an integration.', 409);
        $feature = ComputeRules::FEATURE[$action] ?? null;
        if (! $feature || ! (ComputeFactory::for($account)->capabilities()[$feature] ?? false)) {
            throw ApiException::make('unsupported', 'This operation is not available for this server\'s provider.', 422);
        }
        try {
            $op = DB::transaction(function () use ($server, $account, $action, $params, $secretValues, $key, $actor, $ip) {
                $row = Server::query()->whereKey($server->id)->lockForUpdate()->firstOrFail();
                ComputeRules::assertCan($row, $action);
                $op = ComputeOperation::query()->create([
                    'server_id' => $row->id, 'provider_account_id' => $account->id, 'action' => $action, 'status' => 'queued', 'stage' => 'perform', 'exclusive' => true,
                    'attempts' => 0, 'max_attempts' => (int) config('nelsis.compute.max_attempts', 5), 'polls' => 0, 'idempotency_key' => $key, 'params' => $params,
                    'secrets' => $secretValues ?: null, 'deadline_at' => now()->addSeconds($this->deadlineSeconds($action)),
                    'requested_by_type' => $actor?->getMorphClass(), 'requested_by_id' => $actor?->getKey(), 'request_ip' => $ip,
                ]);
                $this->machine->event($row, 'operation_queued', null, null, $op->id, $actor, ['action' => $action], $ip);
                if ($working = ComputeRules::WORKING[$action] ?? null) {
                    if ($row->status !== $working) {
                        $this->machine->transition($row, $working, $op->id, $actor, ['action' => $action], null, [], $ip);
                    }
                }

                return $op;
            });
        } catch (UniqueConstraintViolationException) {
            $existing = ComputeOperation::query()->where('idempotency_key', $key)->first();
            if ($existing) {
                return $existing;
            }
            throw ApiException::make('operation_in_progress', 'Another change to this server is still running. Wait for it to finish.', 409);
        }
        RunComputeOperation::dispatch($op->id)->afterCommit();

        return $op;
    }

    private function deadlineSeconds(string $action): int
    {
        $d = (array) config('nelsis.compute.deadlines', []);

        return (int) ($d[$action] ?? $d[str_starts_with($action, 'backup') ? 'backup_create' : 'default'] ?? 900);
    }

    /** One tick of the operation: perform, poll, or confirm. Idempotent: a stale or duplicate job does nothing. */
    public function run(string $id): void
    {
        /** @var ComputeOperation|null $op */
        $op = DB::transaction(function () use ($id) {
            $op = ComputeOperation::query()->whereKey($id)->lockForUpdate()->first();
            if (! $op || ! in_array($op->status, ['queued', 'retrying', 'waiting'], true) || ($op->next_attempt_at && $op->next_attempt_at->isFuture())) {
                return null;
            }
            $fresh = in_array($op->status, ['queued', 'retrying'], true);
            $op->forceFill(['status' => 'running', 'attempts' => $fresh ? $op->attempts + 1 : $op->attempts, 'started_at' => $op->started_at ?? now(), 'next_attempt_at' => null])->save();

            return $op;
        });
        if (! $op) {
            return;
        }
        $server = $op->server_id ? Server::query()->find($op->server_id) : null;
        ProviderHttp::$operationId = $op->id;
        ProviderHttp::$attempt = $op->attempts;
        try {
            if (! $server) {
                throw ComputeException::permanent('The server record is gone.');
            }
            $account = ProviderAccount::query()->with('provider')->findOrFail($op->provider_account_id);
            if ($account->status !== 'active') {
                throw ComputeException::config('This provider account is disabled.');
            }
            $this->tick($op, $server, ComputeFactory::for($account));
        } catch (ComputeException $e) {
            $this->failed($op, $server, $e);
        } catch (Throwable $e) {
            Log::error('compute.operation_error', ['operation' => $op->id, 'error' => $e->getMessage(), 'class' => $e::class]);
            $this->failed($op, $server, ComputeException::permanent('Unexpected error while talking to the provider.'));
        } finally {
            ProviderHttp::$operationId = null;
            ProviderHttp::$attempt = 0;
        }
    }

    /** Safety net for retries or polls whose delayed job was lost (the scheduler runs this every minute). */
    public function dispatchDue(): int
    {
        $ids = ComputeOperation::query()->where(fn ($q) => $q->whereIn('status', ['retrying', 'waiting'])->where('next_attempt_at', '<=', now())
            ->orWhere(fn ($w) => $w->where('status', 'queued')->where('created_at', '<', now()->subMinutes(2)))
            ->orWhere(fn ($w) => $w->where('status', 'running')->where('updated_at', '<', now()->subMinutes(15))))->limit(200)->pluck('id');
        foreach ($ids as $id) {
            ComputeOperation::query()->whereKey($id)->where('status', 'running')->update(['status' => 'retrying', 'next_attempt_at' => now()]);
            RunComputeOperation::dispatch($id);
        }

        return $ids->count();
    }

    public function retry(ComputeOperation $op): ComputeOperation
    {
        if (! in_array($op->status, ['failed', 'dead'], true)) {
            return $op;
        }
        if ($op->secrets === null && $op->action === 'create') {
            // nothing to restore: create carries no input secret
        }
        $op->forceFill(['status' => 'queued', 'stage' => 'perform', 'max_attempts' => $op->attempts + (int) config('nelsis.compute.max_attempts', 5), 'error' => null, 'error_kind' => null,
            'next_attempt_at' => null, 'finished_at' => null, 'deadline_at' => now()->addSeconds($this->deadlineSeconds($op->action))])->save();
        if ($op->action === 'create' && $op->server_id) {
            $server = Server::query()->find($op->server_id);
            if ($server && $server->status === 'failed') {
                $this->machine->transition($server, 'provisioning', $op->id, null, ['retry' => true]);
            }
        }
        RunComputeOperation::dispatch($op->id)->afterCommit();

        return $op;
    }

    /** Staff: the operation will never be finished by the system. */
    public function cancel(ComputeOperation $op, ?Model $actor, string $reason): void
    {
        if (! $op->open() && ! in_array($op->status, ['failed', 'dead'], true)) {
            return;
        }
        $op->forceFill(['status' => 'cancelled', 'error' => $reason, 'secrets' => null, 'finished_at' => now()])->save();
        if ($server = $op->server_id ? Server::query()->find($op->server_id) : null) {
            $this->revert($op, $server, "Cancelled by staff: {$reason}");
            $this->machine->event($server, 'operation_cancelled', null, null, $op->id, $actor, ['reason' => $reason]);
        }
    }

    // ---- the tick ------------------------------------------------------------------------------------

    private function tick(ComputeOperation $op, Server $server, ComputeAdapter $adapter): void
    {
        $r = (array) ($op->result ?? []);
        $run = (array) ($r['_run'] ?? ['steps' => null, 'i' => 0, 'state' => [], 'task' => null]);
        $params = $this->enrich($op, $server, $adapter, (array) $op->params);
        $secrets = (array) ($op->secrets ?? []);
        $ref = ServerRef::of($server);

        if ($op->action === 'create') {
            [$ref, $run] = $this->prepareCreate($op, $server, $adapter, $ref, $run);
            if (! empty($run['adopted']) && $run['steps'] === null) {
                $run['steps'] = [];
            }
        }
        if ($run['steps'] === null) {
            $info0 = $this->readInfo($adapter, $ref);
            $run['steps'] = $adapter->plan($op->action, new StepContext($ref, null, $params, [], $info0));
            $run['i'] = 0;
        }
        $steps = (array) $run['steps'];

        // 1. waiting on a provider task
        if (! empty($run['task'])) {
            $t = $adapter->task($ref, (string) $run['task']);
            if ($t['state'] === 'running') {
                $this->wait($op, $run, 'wait');

                return;
            }
            if ($t['state'] === 'failed') {
                throw ComputeException::permanent('The provider reported the action failed: '.($t['message'] ?? 'no reason given'));
            }
            $run['task'] = null;
            $run['i']++;
            $op->forceFill(['provider_task' => null, 'stage' => 'perform', 'polls' => 0])->save();
        }

        // 2. send the remaining steps; stop at the first one that returns a task
        while ($run['i'] < count($steps)) {
            $info = $this->readInfo($adapter, ServerRef::of($server->refresh()));
            $spec = in_array($op->action, ['create', 'reinstall'], true) ? $this->spec($server, $adapter, $op, $run, $params) : null;
            $ctx = new StepContext(ServerRef::of($server), $spec, $params, (array) $run['state'], $info);
            if ($op->action === 'create' && ! empty($run['state']['ref'])) {
                $ctx = new StepContext(new ServerRef((string) $run['state']['ref'], $run['state']['node'] ?? $server->provider_node, $server->hostname), $spec, $params, (array) $run['state'], $info);
            }
            $res = $adapter->step((string) $steps[$run['i']], $ctx);
            $run['state'] = array_merge((array) $run['state'], $res->state);
            if ($res->password) {
                $secrets['root_password'] = $res->password;
                $op->forceFill(['secrets' => $secrets]);
            }
            $r = array_merge($r, $res->result);
            if (! empty($res->state['ref'])) { // remember where the provider put it before anything else can fail
                $server->forceFill(['provider_ref' => (string) $res->state['ref'], 'provider_node' => $res->state['node'] ?? $server->provider_node])->save();
            }
            if ($res->task !== null) {
                $run['task'] = $res->task;
                $op->forceFill(['provider_task' => $res->task, 'result' => array_merge($r, ['_run' => $run]), 'stage' => 'wait', 'polls' => 0])->save();
                $this->wait($op, $run, 'wait');

                return;
            }
            $run['i']++;
            $op->forceFill(['result' => array_merge($r, ['_run' => $run])])->save();
        }

        // 3. confirm by reading the server back
        $this->confirm($op, $server, $adapter, $run, $r);
    }

    /**
     * Values only the runner can supply: the image's provider id and the provider-side ids of the server's SSH keys
     * (keys are registered at the provider on first use).
     *
     * @param  array<string, mixed>  $p
     * @return array<string, mixed>
     */
    private function enrich(ComputeOperation $op, Server $server, ComputeAdapter $adapter, array $p): array
    {
        if (! in_array($op->action, ['reinstall', 'rescue_on'], true)) {
            return $p;
        }
        if ($op->action === 'reinstall') {
            $p['image'] = (string) DB::table('os_templates')->where('id', $p['os_template_id'] ?? $server->os_template_id)->value('provider_ref');
        }
        $ids = $p['ssh_key_ids'] ?? DB::table('server_ssh_keys')->where('server_id', $server->id)->pluck('ssh_key_id')->all();
        $keys = $ids ? DB::table('compute_ssh_keys')->where('organization_id', $server->organization_id)->whereIn('id', $ids)->get(['id', 'name', 'public_key']) : collect();
        $p['ssh_public_keys'] = $keys->pluck('public_key')->all();
        $refs = [];
        if ($adapter->capabilities()['ssh_keys'] ?? false) {
            foreach ($keys as $k) {
                $refs[] = $this->keyRef($adapter, (string) $server->provider_account_id, $k->id, $k->name, $k->public_key);
            }
        }
        $p['ssh_key_refs'] = $refs;

        return $p;
    }

    /** @param array<string, mixed> $run */
    private function wait(ComputeOperation $op, array $run, string $stage): void
    {
        if ($op->deadline_at && $op->deadline_at->isPast()) {
            throw ComputeException::ambiguous('The provider has not finished within the allowed time.');
        }
        $polls = (array) config('nelsis.compute.poll_seconds', [3, 5, 10, 20, 30, 60]);
        $delay = (int) $polls[min($op->polls, count($polls) - 1)];
        $op->forceFill(['status' => 'waiting', 'stage' => $stage, 'polls' => $op->polls + 1, 'next_attempt_at' => now()->addSeconds($delay),
            'result' => array_merge((array) ($op->result ?? []), ['_run' => $run])])->save();
        RunComputeOperation::dispatch($op->id)->delay(now()->addSeconds($delay));
    }

    /** @param array<string, mixed> $run @param array<string, mixed> $r */
    private function confirm(ComputeOperation $op, Server $server, ComputeAdapter $adapter, array $run, array $r): void
    {
        $ref = ! empty($run['state']['ref']) ? new ServerRef((string) $run['state']['ref'], $run['state']['node'] ?? $server->provider_node, $server->hostname) : ServerRef::of($server);
        $info = $this->readInfo($adapter, $ref);
        $problem = $this->mismatch($op, $server, $info, $adapter);
        if ($problem !== null) {
            $op->forceFill(['stage' => 'confirm']);
            if ($op->deadline_at && $op->deadline_at->isPast()) {
                throw ComputeException::ambiguous("Not confirmed by the provider: {$problem}");
            }
            $this->wait($op, $run, 'confirm');

            return;
        }
        $this->finish($op, $server, $info, $r);
    }

    /** @param array<string, mixed>|null $info */
    private function mismatch(ComputeOperation $op, Server $server, ?array $info, ComputeAdapter $adapter): ?string
    {
        $p = (array) $op->params;
        $a = $op->action;
        if ($a === 'terminate') {
            return $info === null || ($adapter->capabilities()['order'] ?? false) ? null : 'the server still exists';
        }
        if (in_array($a, ['snapshot_delete', 'backup_delete', 'auto_backup_on', 'auto_backup_off', 'firewall', 'rdns', 'snapshot_create', 'backup_create', 'snapshot_restore', 'backup_restore', 'gpu_attach', 'gpu_detach'], true)) {
            return $info === null && ! in_array($a, ['snapshot_delete', 'backup_delete'], true) ? 'the server cannot be found' : null;
        }
        if ($info === null) {
            return 'the server cannot be found';
        }
        $power = $info['power'];
        $ready = $power === 'unknown' && ($info['state'] ?? '') === 'ready';
        $ok = match ($a) {
            'create' => $power === 'running' || $ready,
            'start', 'unsuspend', 'reboot', 'hard_reboot' => $power === 'running' || $ready,
            'stop', 'force_stop', 'suspend' => $power === 'stopped' || ($a === 'suspend' && $info['suspended'] === true),
            'reinstall' => ! ($info['locked'] ?? false) && ($power === 'running' || $ready),
            'rescue_on' => $info['rescue'] !== false,
            'rescue_off' => $info['rescue'] !== true,
            'resize' => ! ($info['locked'] ?? false) && ($info['vcpu'] === null || ! isset($p['vcpu']) || $info['vcpu'] === (int) $p['vcpu']) && ($info['ram_mb'] === null || ! isset($p['ram_mb']) || abs($info['ram_mb'] - (int) $p['ram_mb']) <= 64),
            default => true,
        };

        return $ok ? null : "the server reports {$info['state']} ({$power})";
    }

    /** @return array<string, mixed>|null */
    private function readInfo(ComputeAdapter $adapter, ServerRef $ref): ?array
    {
        if ($ref->ref === '') {
            return null;
        }

        return $adapter->info($ref);
    }

    // ---- create --------------------------------------------------------------------------------------

    /**
     * Before the first provider call of a create: look for a server we already made under this name (a
     * retry after a timeout must not make a second one), or choose the provider-side id (Proxmox) and
     * save it so nothing else can take it.
     *
     * @param  array<string, mixed>  $run
     * @return array{0: ServerRef, 1: array<string, mixed>}
     */
    private function prepareCreate(ComputeOperation $op, Server $server, ComputeAdapter $adapter, ServerRef $ref, array $run): array
    {
        if (! empty($run['prepared'])) {
            return [$ref, $run];
        }
        $found = $adapter->findByName($server->hostname);
        if ($found) {
            $other = Server::query()->where('provider_account_id', $server->provider_account_id)->where('provider_ref', $found['ref'])->where('id', '!=', $server->id)->whereNotIn('status', ['terminated', 'failed'])->exists();
            if ($other) {
                throw ComputeException::permanent("The provider already has a different server named {$server->hostname}.");
            }
            $server->forceFill(['provider_ref' => $found['ref'], 'provider_node' => $found['node'] ?? null])->save();
            $run['state'] = ['ref' => $found['ref'], 'node' => $found['node'] ?? null];
            $run['steps'] = [];
            $run['adopted'] = true;
            $this->machine->event($server, 'adopted_existing', null, null, $op->id, null, ['provider_ref' => $found['ref']]);
        } elseif (! $server->provider_ref && ($id = $this->reserve($adapter, $server))) {
            $run['state'] = ['ref' => $id];
        }
        $run['prepared'] = true;
        $op->forceFill(['result' => array_merge((array) ($op->result ?? []), ['_run' => $run])])->save();

        return [ServerRef::of($server->refresh()), $run];
    }

    private function reserve(ComputeAdapter $adapter, Server $server): ?string
    {
        for ($i = 0; $i < 6; $i++) {
            $id = $adapter->reserveRef();
            if ($id === null) {
                return null;
            }
            try {
                $server->forceFill(['provider_ref' => $id])->save();

                return $id;
            } catch (UniqueConstraintViolationException) {
                usleep(random_int(50_000, 300_000));
            }
        }
        throw ComputeException::transient('Could not reserve a unique id at the provider.');
    }

    /** @param array<string, mixed> $run @param array<string, mixed> $params */
    private function spec(Server $server, ComputeAdapter $adapter, ComputeOperation $op, array $run, array $params): ServerSpec
    {
        $profile = $server->compute_profile_id ? DB::table('compute_profiles')->where('id', $server->compute_profile_id)->first() : null;
        $pspec = $profile ? (array) json_decode((string) $profile->spec, true) : [];
        $tpl = DB::table('os_templates')->where('id', $params['os_template_id'] ?? $server->os_template_id)->first();
        $keys = DB::table('server_ssh_keys as s')->join('compute_ssh_keys as k', 'k.id', '=', 's.ssh_key_id')->where('s.server_id', $server->id)->get(['k.id', 'k.name', 'k.public_key']);
        $refs = [];
        foreach ($keys as $k) {
            $refs[] = $this->keyRef($adapter, $server->provider_account_id, $k->id, $k->name, $k->public_key);
        }
        $gpu = DB::table('gpu_devices')->where('server_id', $server->id)->get(['device_ref', 'node'])->map(fn ($g) => ['ref' => $g->device_ref, 'node' => $g->node])->all();
        $vmid = $run['state']['ref'] ?? $server->provider_ref;

        return new ServerSpec($server->hostname, (string) ($pspec['plan'] ?? ''), $tpl?->provider_ref, $pspec['location'] ?? null, $server->vcpu, $server->ram_mb, $server->disk_gb, $refs, $gpu, $pspec,
            $server->provider_node ?? ($pspec['node'] ?? null), $vmid, (bool) ($pspec['ipv6'] ?? true), $server->id, $keys->pluck('public_key')->all());
    }

    private function keyRef(ComputeAdapter $adapter, string $accountId, string $keyId, string $name, string $publicKey): string
    {
        $ref = DB::table('compute_ssh_key_refs')->where(['ssh_key_id' => $keyId, 'provider_account_id' => $accountId])->value('provider_ref');
        if ($ref) {
            return (string) $ref;
        }
        $ref = $adapter->registerSshKey('nelsis-'.substr($keyId, -10), $publicKey);
        DB::table('compute_ssh_key_refs')->insertOrIgnore(['ssh_key_id' => $keyId, 'provider_account_id' => $accountId, 'provider_ref' => $ref]);

        return $ref;
    }

    // ---- outcomes ------------------------------------------------------------------------------------

    /** @param array<string, mixed>|null $info @param array<string, mixed> $result */
    private function finish(ComputeOperation $op, Server $server, ?array $info, array $result): void
    {
        unset($result['_run']);
        DB::transaction(function () use ($op, $server, $info, $result) {
            $secrets = (array) ($op->secrets ?? []);
            $op->forceFill(['status' => 'succeeded', 'stage' => 'confirm', 'result' => $result, 'secrets' => null, 'error' => null, 'error_kind' => null, 'finished_at' => now(), 'next_attempt_at' => null])->save();
            if (! empty($secrets['root_password'])) {
                $this->secrets->store($server->refresh(), 'root_password', (string) $secrets['root_password']);
            }
            $this->apply($op, $server->refresh(), $info, $result);
            $this->machine->event($server, 'operation_succeeded', null, null, $op->id, null, ['action' => $op->action]);
        });
        if ($op->action === 'create') {
            $this->afterCreate($server->refresh());
        }
    }

    /** @param array<string, mixed>|null $info @param array<string, mixed> $r */
    private function apply(ComputeOperation $op, Server $server, ?array $info, array $r): void
    {
        $p = (array) $op->params;
        $now = now();
        $syncPatch = $info ? ['power_state' => $this->power($info), 'power_synced_at' => $now] : [];
        if ($info) {
            $this->writeIps($server, $info);
        }
        switch ($op->action) {
            case 'create':
                $this->machine->transition($server, 'active', $op->id, null, [], null, $syncPatch + ['confirmed_at' => $now, 'console_available' => (bool) ($this->caps($server)['console'] ?? false),
                    'vcpu' => $info['vcpu'] ?? $server->vcpu, 'ram_mb' => $info['ram_mb'] ?? $server->ram_mb, 'disk_gb' => $info['disk_gb'] ?? $server->disk_gb]);
                break;
            case 'reinstall':
                $this->machine->transition($server, 'active', $op->id, null, [], null, $syncPatch + ['root_password_delivered_at' => null, 'os_template_id' => $p['os_template_id'] ?? $server->os_template_id]);
                if (isset($p['ssh_key_ids'])) {
                    DB::table('server_ssh_keys')->where('server_id', $server->id)->delete();
                    foreach ((array) $p['ssh_key_ids'] as $kid) {
                        DB::table('server_ssh_keys')->insertOrIgnore(['server_id' => $server->id, 'ssh_key_id' => $kid]);
                    }
                }
                break;
            case 'resize':
                $this->machine->transition($server, 'active', $op->id, null, [], null, $syncPatch + array_filter(['vcpu' => $p['vcpu'] ?? null, 'ram_mb' => $p['ram_mb'] ?? null, 'disk_gb' => $p['disk_gb'] ?? null,
                    'compute_profile_id' => $p['compute_profile_id'] ?? null], fn ($v) => $v !== null));
                break;
            case 'rescue_on':
                $this->machine->transition($server, 'rescue', $op->id, null, [], null, $syncPatch);
                break;
            case 'rescue_off':
                $this->machine->transition($server, 'active', $op->id, null, [], null, $syncPatch);
                break;
            case 'suspend':
                $this->machine->transition($server, 'suspended', $op->id, null, ['reason' => $p['reason'] ?? 'billing'], null, $syncPatch);
                break;
            case 'unsuspend':
                $this->machine->transition($server, 'active', $op->id, null, [], null, $syncPatch);
                break;
            case 'terminate':
                $this->machine->transition($server, 'terminated', $op->id, null, [], ($this->caps($server)['order'] ?? false) ? 'Cancellation submitted to the provider; the hardware is released at the end of the term.' : null, ['power_state' => 'stopped']);
                DB::table('gpu_devices')->where('server_id', $server->id)->update(['status' => 'free', 'server_id' => null, 'updated_at' => $now]);
                DB::table('services')->where('id', $server->service_id)->whereNot('status', 'terminated')->update(['status' => 'terminated', 'terminated_at' => $now, 'updated_at' => $now]);
                break;
            case 'snapshot_create':
            case 'backup_create':
                DB::table('compute_snapshots')->where('id', $p['snapshot_id'] ?? '')->update(['status' => 'ready', 'provider_ref' => $r['snapshot_ref'] ?? $r['backup_ref'] ?? null,
                    'size_gb' => $r['size_gb'] ?? null, 'updated_at' => $now]);
                break;
            case 'snapshot_delete':
            case 'backup_delete':
                DB::table('compute_snapshots')->where('id', $p['snapshot_id'] ?? '')->update(['status' => 'deleted', 'updated_at' => $now]);
                break;
            case 'snapshot_restore':
            case 'backup_restore':
                $this->machine->transition($server, 'active', $op->id, null, ['restored' => $p['snapshot_id'] ?? null], null, $syncPatch);
                break;
            case 'auto_backup_on':
            case 'auto_backup_off':
                $server->forceFill(['provider_info' => array_merge((array) $server->provider_info, ['auto_backup' => $op->action === 'auto_backup_on'])])->save();
                break;
            case 'firewall':
                $server->forceFill(['firewall_id' => $p['firewall_id'] ?? $server->firewall_id, 'provider_info' => array_merge((array) $server->provider_info, (array) ($r['provider_info'] ?? []))])->save();
                break;
            case 'rdns':
                DB::table('server_ip_addresses')->where(['server_id' => $server->id, 'address' => $p['ip']])->update(['rdns' => ($p['ptr'] ?? '') === '' ? null : $p['ptr'], 'updated_at' => $now]);
                break;
            case 'gpu_attach':
                DB::table('gpu_devices')->where('id', $p['gpu_device_id'])->where('status', 'free')->update(['status' => 'allocated', 'server_id' => $server->id, 'updated_at' => $now]);
                $this->syncGpuCount($server, (string) $p['gpu_model_id']);
                break;
            case 'gpu_detach':
                DB::table('gpu_devices')->where(['id' => $p['gpu_device_id'], 'server_id' => $server->id])->update(['status' => 'free', 'server_id' => null, 'updated_at' => $now]);
                $this->syncGpuCount($server, (string) $p['gpu_model_id']);
                break;
            default:
                if ($syncPatch) {
                    $server->forceFill($syncPatch)->save();
                }
        }
        $this->finishJob($p, 'succeeded', null);
    }

    private function syncGpuCount(Server $server, string $modelId): void
    {
        $n = DB::table('gpu_devices')->where(['server_id' => $server->id, 'gpu_model_id' => $modelId])->count();
        if ($n === 0) {
            DB::table('gpu_allocations')->where(['server_id' => $server->id, 'gpu_model_id' => $modelId])->delete();

            return;
        }
        DB::table('gpu_allocations')->updateOrInsert(['server_id' => $server->id, 'gpu_model_id' => $modelId], ['id' => strtolower((string) Str::ulid()), 'count' => $n, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function failed(ComputeOperation $op, ?Server $server, ComputeException $e): void
    {
        $op->refresh();
        if ($e->retryAfter !== null) { // rate limited: wait, and do not use up an attempt
            $op->forceFill(['status' => 'retrying', 'attempts' => max(0, $op->attempts - 1), 'error' => $e->getMessage(), 'error_kind' => 'transient', 'next_attempt_at' => now()->addSeconds($e->retryAfter)])->save();
            RunComputeOperation::dispatch($op->id)->delay(now()->addSeconds($e->retryAfter));

            return;
        }
        $delays = (array) config('nelsis.compute.retry_delays', [30, 120, 600, 1800, 7200]);
        if ($e->kind === 'transient' && $op->attempts < $op->max_attempts && (! $op->deadline_at || $op->deadline_at->isFuture())) {
            $delay = (int) ($delays[min($op->attempts - 1, count($delays) - 1)] ?? 600);
            $op->forceFill(['status' => 'retrying', 'error' => $e->getMessage(), 'error_kind' => 'transient', 'next_attempt_at' => now()->addSeconds($delay)])->save();
            RunComputeOperation::dispatch($op->id)->delay(now()->addSeconds($delay));

            return;
        }
        $status = $e->kind === 'transient' ? 'dead' : 'failed';
        DB::transaction(function () use ($op, $server, $e, $status) {
            $op->forceFill(['status' => $status, 'error' => $e->getMessage(), 'error_kind' => $e->kind, 'secrets' => null, 'finished_at' => now(), 'next_attempt_at' => null])->save();
            $this->finishJob((array) $op->params, 'failed', $e->getMessage());
            if ($server) {
                $this->machine->event($server, 'operation_failed', null, null, $op->id, null, ['action' => $op->action, 'kind' => $e->kind, 'error' => $e->getMessage()]);
                $this->revert($op, $server->refresh(), "{$op->action} failed: {$e->getMessage()}");
            }
        });
        if ($op->action === 'create' && $server) {
            $service = Service::query()->find($server->service_id);
            if ($service) {
                app(Fulfilment::class)->adapterFailed($service, 'The provider did not create the server: '.$e->getMessage());
            }
        }
    }

    /** A failed or cancelled operation leaves the server in a state staff can act on, never in a "working" state. */
    private function revert(ComputeOperation $op, Server $server, string $message): void
    {
        $to = match ($op->action) {
            'create' => 'failed',
            'reinstall' => 'failed',
            'resize', 'terminate', 'snapshot_restore', 'backup_restore' => in_array($server->previous_status, ['active', 'rescue', 'suspended'], true) ? $server->previous_status : 'active',
            default => null,
        };
        if ($to && in_array($server->status, ['provisioning', 'reinstalling', 'resizing', 'terminating', 'pending'], true)) {
            $this->machine->transition($server, $to, $op->id, null, [], $message);
        } elseif ($server->status === 'failed' || $to === null) {
            $server->forceFill(['status_message' => $message])->save();
        }
        if (in_array($op->action, ['snapshot_create', 'backup_create'], true) && ! empty($op->params['snapshot_id'])) {
            DB::table('compute_snapshots')->where('id', $op->params['snapshot_id'])->where('status', 'creating')->update(['status' => 'failed', 'updated_at' => now()]);
        }
    }

    private function afterCreate(Server $server): void
    {
        $service = Service::query()->find($server->service_id);
        if ($service) {
            app(Fulfilment::class)->adapterCompleted($service, (string) $server->provider_ref, $server->hostname);
        }
    }

    /** Billing asked for a suspension, reinstatement or plan change: do it at the provider when the server is managed. */
    public function fromProvisioningJob(ProvisioningJob $job): void
    {
        if (! in_array($job->action, ['suspend', 'unsuspend', 'resize'], true) || $job->status !== 'queued') {
            return;
        }
        $server = Server::query()->where('service_id', $job->service_id)->where('managed', true)->whereIn('status', ['active', 'rescue', 'suspended'])->first();
        if (! $server) {
            return;
        }
        $params = ['provisioning_job_id' => $job->id, 'reason' => (string) ($job->request['reason'] ?? 'Billing')];
        if ($job->action === 'resize') {
            $planId = $job->request['plan_id'] ?? DB::table('services')->where('id', $job->service_id)->value('plan_id');
            $profile = DB::table('compute_profiles')->where(['plan_id' => $planId, 'provider_account_id' => $server->provider_account_id, 'active' => true])->first();
            if (! $profile) {
                return; // stays a manual job for staff
            }
            $spec = (array) json_decode((string) $profile->spec, true);
            if ($server->kind === 'gpu' || $profile->kind !== $server->kind) {
                return;
            }
            $params += ['plan' => (string) ($spec['plan'] ?? ''), 'vcpu' => (int) ($spec['vcpu'] ?? $server->vcpu), 'ram_mb' => (int) ($spec['ram_mb'] ?? $server->ram_mb),
                'disk_gb' => (int) ($spec['disk_gb'] ?? $server->disk_gb), 'compute_profile_id' => $profile->id, 'upgrade_disk' => (bool) ($spec['upgrade_disk'] ?? true)];
            if (($spec['disk_gb'] ?? 0) < $server->disk_gb) {
                $params['upgrade_disk'] = false; // disks never shrink
                $params['disk_gb'] = $server->disk_gb;
            }
        }
        try {
            $op = $this->enqueue($server, $job->action, $params, [], "pjob:{$job->id}");
        } catch (ApiException) {
            return; // not allowed in the server's current state: staff handle the job
        }
        $job->forceFill(['status' => 'running', 'started_at' => now(), 'request' => array_merge((array) $job->request, ['mode' => 'automated']),
            'response' => ['mode' => 'automated', 'operation_id' => $op->id]])->save();
    }

    /** @param array<string, mixed> $p */
    private function finishJob(array $p, string $status, ?string $error): void
    {
        if (! empty($p['provisioning_job_id'])) {
            ProvisioningJob::query()->whereKey($p['provisioning_job_id'])->where('status', 'running')->update(['status' => $status, 'error' => $error, 'finished_at' => now(), 'updated_at' => now()]);
        }
    }

    /** @return array<string, bool> */
    private function caps(Server $server): array
    {
        $account = ProviderAccount::query()->with('provider')->find($server->provider_account_id);

        return $account ? ComputeFactory::for($account)->capabilities() : [];
    }

    /** @param array<string, mixed> $info */
    private function power(array $info): string
    {
        return match ($info['power']) {
            'running' => 'running', 'stopped' => 'stopped', default => 'unknown',
        };
    }

    /** @param array<string, mixed> $info */
    private function writeIps(Server $server, array $info): void
    {
        $have = DB::table('server_ip_addresses')->where('server_id', $server->id)->pluck('address')->all();
        $first = true;
        foreach ([4 => $info['ipv4'], 6 => $info['ipv6']] as $version => $addrs) {
            foreach ((array) $addrs as $addr) {
                if (in_array($addr, $have, true)) {
                    continue;
                }
                DB::table('server_ip_addresses')->insert(['id' => strtolower((string) Str::ulid()), 'server_id' => $server->id, 'address' => $addr, 'version' => $version,
                    'is_primary' => $version === 4 && ! DB::table('server_ip_addresses')->where(['server_id' => $server->id, 'version' => 4])->exists(), 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }
}

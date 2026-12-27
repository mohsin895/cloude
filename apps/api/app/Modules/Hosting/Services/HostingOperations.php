<?php

declare(strict_types=1);

namespace App\Modules\Hosting\Services;

use App\Modules\Hosting\Jobs\RunHostingOperation;
use App\Modules\Hosting\Models\HostingAccount;
use App\Modules\Hosting\Models\HostingMigration;
use App\Modules\Hosting\Models\HostingOperation;
use App\Modules\Hosting\Models\HostingPackage;
use App\Modules\Hosting\Models\HostingServer;
use App\Modules\Hosting\Panels\AccountRef;
use App\Modules\Hosting\Panels\AccountSpec;
use App\Modules\Hosting\Panels\PanelAdapter;
use App\Modules\Hosting\Panels\PanelException;
use App\Modules\Hosting\Panels\PanelFactory;
use App\Modules\Hosting\Panels\PanelHttp;
use App\Modules\Orders\Services\Fulfilment;
use App\Modules\Provisioning\Models\ProvisioningJob;
use App\Modules\Provisioning\Models\Service;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Every change at a control panel is a HostingOperation: stored first (idempotent by key), run by a
 * queued job, retried with backoff on transient failures, and only then reflected in our records.
 * Lifecycle results (active, suspended, terminated) are written after the panel confirmed them, by
 * reading the account back — a failed or unconfirmed create never makes a service active.
 */
final class HostingOperations
{
    /** Actions that change the account's lifecycle (and may be tied to a provisioning job). */
    public const LIFECYCLE = ['create', 'suspend', 'unsuspend', 'terminate', 'change_package'];

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, string>  $secrets
     */
    public function enqueue(HostingServer $server, ?HostingAccount $account, string $action, array $params, array $secrets, string $key, ?Model $actor = null, ?int $maxAttempts = null): HostingOperation
    {
        $op = HostingOperation::query()->where('idempotency_key', $key)->first();
        if ($op) {
            return $op;
        }
        $op = HostingOperation::query()->create([
            'hosting_server_id' => $server->id, 'hosting_account_id' => $account?->id, 'action' => $action, 'status' => 'queued', 'attempts' => 0,
            'max_attempts' => $maxAttempts ?? (int) config('nelsis.hosting.max_attempts', 5), 'idempotency_key' => $key, 'params' => $params,
            'secrets' => $secrets ?: null, 'requested_by_type' => $actor?->getMorphClass(), 'requested_by_id' => $actor?->getKey(),
        ]);
        RunHostingOperation::dispatch($op->id)->afterCommit();

        return $op;
    }

    public function run(string $id): void
    {
        /** @var HostingOperation|null $op */
        $op = DB::transaction(function () use ($id) {
            $op = HostingOperation::query()->whereKey($id)->lockForUpdate()->first();
            if (! $op || ! in_array($op->status, ['queued', 'retrying'], true) || ($op->next_attempt_at && $op->next_attempt_at->isFuture())) {
                return null;
            }
            $op->forceFill(['status' => 'running', 'attempts' => $op->attempts + 1, 'started_at' => $op->started_at ?? now(), 'next_attempt_at' => null])->save();

            return $op;
        });
        if (! $op) {
            return;
        }
        $server = HostingServer::query()->findOrFail($op->hosting_server_id);
        $account = $op->hosting_account_id ? HostingAccount::query()->find($op->hosting_account_id) : null;
        PanelHttp::$operationId = $op->id;
        PanelHttp::$attempt = $op->attempts;
        try {
            if ($server->status === 'disabled') {
                throw PanelException::config('This server is disabled.');
            }
            $result = $this->execute(PanelFactory::for($server), $op, $account);
        } catch (PanelException $e) {
            $this->failed($op, $account, $e->getMessage(), $e->kind);

            return;
        } catch (Throwable $e) {
            Log::error('hosting.operation_error', ['operation' => $op->id, 'error' => $e->getMessage()]);
            $this->failed($op, $account, 'Unexpected error while talking to the panel.', 'permanent');

            return;
        } finally {
            PanelHttp::$operationId = null;
            PanelHttp::$attempt = 0;
        }
        DB::transaction(function () use ($op, $account, $result) {
            $op->forceFill(['status' => 'succeeded', 'result' => $result, 'secrets' => null, 'error' => null, 'error_kind' => null, 'finished_at' => now()])->save();
            $this->succeeded($op, $account, $result);
        });
    }

    /** Staff retry of a failed or dead operation: one more round of attempts. */
    public function retry(HostingOperation $op): HostingOperation
    {
        if (! in_array($op->status, ['failed', 'dead'], true)) {
            return $op;
        }
        if ($op->secrets === null && in_array($op->action, ['create', 'password', 'db_create', 'ftp_create', 'ssl_install', 'migrate_create'], true)) {
            // The password was wiped when the operation ended; create ones get a fresh random password.
            $op->secrets = in_array($op->action, ['create', 'migrate_create'], true) ? ['password' => Passwords::generate()] : null;
            if ($op->secrets === null) {
                throw new PanelException('This operation carried a password that is no longer stored. Ask for it to be done again.', 'config');
            }
        }
        $op->forceFill(['status' => 'queued', 'max_attempts' => $op->attempts + (int) config('nelsis.hosting.max_attempts', 5), 'error' => null, 'error_kind' => null,
            'next_attempt_at' => null, 'finished_at' => null])->save();
        if ($op->action === 'create' && $op->hosting_account_id) {
            HostingAccount::query()->whereKey($op->hosting_account_id)->where('status', 'failed')->update(['status' => 'provisioning', 'status_message' => null, 'updated_at' => now()]);
        }
        RunHostingOperation::dispatch($op->id)->afterCommit();

        return $op;
    }

    /** Safety net for retries whose delayed job was lost (the scheduler runs this every minute). */
    public function dispatchDue(): int
    {
        $ids = HostingOperation::query()->where(fn ($q) => $q->where('status', 'retrying')->where('next_attempt_at', '<=', now())
            ->orWhere(fn ($w) => $w->where('status', 'queued')->where('created_at', '<', now()->subMinutes(5))))->limit(200)->pluck('id');
        foreach ($ids as $id) {
            RunHostingOperation::dispatch($id);
        }

        return $ids->count();
    }

    /** Billing asked for a suspension or reinstatement: do it at the panel when the account is managed. */
    public function fromProvisioningJob(ProvisioningJob $job): void
    {
        if (! in_array($job->action, ['suspend', 'unsuspend', 'resize'], true) || $job->status !== 'queued') {
            return;
        }
        $account = HostingAccount::query()->where('service_id', $job->service_id)->whereIn('status', ['active', 'suspended'])->whereNotNull('hosting_server_id')->first();
        if (! $account) {
            return;
        }
        $server = HostingServer::query()->findOrFail($account->hosting_server_id);
        if ($job->action === 'resize') {
            $planId = $job->request['plan_id'] ?? DB::table('services')->where('id', $job->service_id)->value('plan_id');
            $package = HostingPackage::query()->where(['plan_id' => $planId, 'panel' => $server->panel, 'active' => true])->first();
            if (! $package) {
                return; // stays a manual job for staff
            }
            $op = $this->enqueue($server, $account, 'change_package', ['package' => $package->package_name, 'hosting_package_id' => $package->id,
                'limits' => $package->limits, 'provisioning_job_id' => $job->id], [], "pjob:{$job->id}");
        } else {
            $op = $this->enqueue($server, $account, $job->action, ['reason' => (string) ($job->request['reason'] ?? 'Billing'), 'provisioning_job_id' => $job->id], [], "pjob:{$job->id}");
        }
        $job->forceFill(['status' => 'running', 'started_at' => now(), 'request' => array_merge((array) $job->request, ['mode' => 'automated']),
            'response' => ['mode' => 'automated', 'operation_id' => $op->id]])->save();
    }

    /** @return array<string, mixed> */
    private function execute(PanelAdapter $panel, HostingOperation $op, ?HostingAccount $account): array
    {
        $p = (array) $op->params;
        $s = (array) ($op->secrets ?? []);
        $ref = $account ? AccountRef::of($account) : new AccountRef((string) ($p['username'] ?? ''), (string) ($p['domain'] ?? ''), $p['panel_ref'] ?? null);
        $need = function (string $feature) use ($panel, $op) {
            if (! ($panel->capabilities()[$feature] ?? false)) {
                throw PanelException::unsupported(ucfirst((string) HostingServer::query()->whereKey($op->hosting_server_id)->value('panel')), str_replace('_', ' ', ucfirst($feature)));
            }
        };

        switch ($op->action) {
            case 'create':
            case 'migrate_create':
                $spec = new AccountSpec((string) $p['username'], (string) $p['domain'], (string) $p['email'], (string) ($s['password'] ?? Passwords::generate()),
                    (string) $p['package'], (array) ($p['limits'] ?? []), (bool) ($p['reseller'] ?? false), $p['owner'] ?? null, $p['ip'] ?? null);
                // A retry after a timeout may find the account already created: confirm rather than create twice.
                $existing = $panel->accountInfo(new AccountRef($spec->username, $spec->domain, $p['panel_ref'] ?? null));
                if ($existing && ($existing['domain'] === null || strcasecmp((string) $existing['domain'], $spec->domain) === 0) && ! empty($p['panel_ref'])) {
                    return ['panel_ref' => $p['panel_ref'], 'confirmed' => true, 'existing' => true];
                }
                if ($existing && strcasecmp((string) $existing['domain'], $spec->domain) !== 0) {
                    throw PanelException::permanent("The username {$spec->username} is already used on this server for another domain.");
                }
                if (! $existing) {
                    $created = $panel->createAccount($spec);
                    $ref = new AccountRef($spec->username, $spec->domain, $created['panel_ref']);
                    $p['panel_ref'] = $created['panel_ref'];
                    $op->forceFill(['params' => $p])->save(); // remember the panel's ids before verifying
                } else {
                    $ref = new AccountRef($spec->username, $spec->domain, null);
                }
                if ($panel->accountInfo($ref) === null) {
                    throw PanelException::transient('The panel accepted the request but does not list the account yet.');
                }
                if (! empty($spec->limits) && ! $spec->reseller && ($panel->capabilities()['set_limits'] ?? false) && ($p['apply_limits'] ?? false)) {
                    $panel->setLimits($ref, $spec->limits);
                }

                return ['panel_ref' => $ref->panelRef, 'confirmed' => true];

            case 'suspend':
                $panel->suspend($ref, (string) ($p['reason'] ?? 'Suspended'));
                $info = $panel->accountInfo($ref) ?? throw PanelException::permanent('The panel no longer lists this account.');
                if ($info['suspended'] === false) {
                    throw PanelException::transient('The panel does not show the account as suspended yet.');
                }

                return ['confirmed' => $info['suspended'] === true];

            case 'unsuspend':
                $panel->unsuspend($ref);
                $info = $panel->accountInfo($ref) ?? throw PanelException::permanent('The panel no longer lists this account.');
                if ($info['suspended'] === true) {
                    throw PanelException::transient('The panel still shows the account as suspended.');
                }

                return ['confirmed' => $info['suspended'] === false];

            case 'terminate':
                if ($panel->accountInfo($ref) !== null) {
                    $panel->terminate($ref);
                }
                if ($panel->accountInfo($ref) !== null) {
                    throw PanelException::transient('The panel still lists the account.');
                }

                return ['confirmed' => true];

            case 'change_package':
                $need('change_package');
                $panel->changePackage($ref, (string) $p['package']);

                return ['package' => $p['package']];

            case 'set_limits':
                $need('set_limits');
                $panel->setLimits($ref, (array) $p['limits']);

                return ['limits' => $p['limits']];

            case 'password':
                $need('password');
                $panel->setPassword($ref, (string) ($s['password'] ?? throw PanelException::config('No password was supplied.')));

                return [];

            case 'sync':
                $info = $panel->accountInfo($ref);
                $usage = $info && ($panel->capabilities()['usage'] ?? false) ? $panel->usage($ref) : null;

                return ['exists' => $info !== null, 'suspended' => $info['suspended'] ?? null, 'package' => $info['package'] ?? null, 'usage' => $usage];

            case 'db_create':
                $need('databases');
                $panel->createDatabase($ref, (string) $p['name'], (string) $p['user'], (string) ($s['password'] ?? ''));

                return ['name' => $p['name'], 'user' => $p['user']];

            case 'db_delete':
                $need('databases');
                $panel->deleteDatabase($ref, (string) $p['name'], $p['user'] ?? null);

                return ['name' => $p['name']];

            case 'ftp_create':
                $need('ftp');
                $panel->createFtp($ref, (string) $p['login'], (string) ($s['password'] ?? ''), isset($p['quota_mb']) ? (int) $p['quota_mb'] : null, (string) ($p['directory'] ?? 'public_html'));

                return ['login' => $p['login']];

            case 'ftp_delete':
                $need('ftp');
                $panel->deleteFtp($ref, (string) $p['login']);

                return ['login' => $p['login']];

            case 'dns_add':
                $need('dns');
                $panel->addDnsRecord($ref, (string) $p['domain'], (array) $p['record']);

                return ['record' => $p['record']];

            case 'dns_delete':
                $need('dns');
                $panel->deleteDnsRecord($ref, (string) $p['domain'], (array) $p['record']);

                return ['record' => $p['record']];

            case 'ssl_install':
                $need('ssl_install');
                $panel->installSsl($ref, (string) $p['domain'], (string) ($s['certificate'] ?? ''), (string) ($s['private_key'] ?? ''), $s['ca_bundle'] ?? null);

                return ['domain' => $p['domain']];

            case 'autossl':
                $need('autossl');
                $panel->requestAutoSsl($ref);

                return [];

            case 'backup_create':
                $need('backups');
                $panel->createBackup($ref);

                return [];
        }

        throw PanelException::config("Unknown operation {$op->action}.");
    }

    /** @param array<string, mixed> $result */
    private function succeeded(HostingOperation $op, ?HostingAccount $account, array $result): void
    {
        $p = (array) $op->params;
        $this->finishJob($p, 'succeeded', null);
        if ($op->action === 'migrate_create') {
            $this->migrationStep($p['migration_id'] ?? null, 'create_target', 'done', null, ['panel_ref' => $result['panel_ref'] ?? null]);

            return;
        }
        if (! $account) {
            return;
        }
        $now = CarbonImmutable::now();
        switch ($op->action) {
            case 'create':
                $account->forceFill(['status' => 'active', 'server_ref' => $result['panel_ref'] ?? $account->server_ref, 'panel_confirmed_at' => $now, 'status_message' => null])->save();
                $server = HostingServer::query()->find($account->hosting_server_id);
                if ($server && (PanelFactory::for($server)->capabilities()['usage'] ?? false)) {
                    $this->enqueue($server, $account, 'sync', ['trigger' => 'created'], [], "sync:{$account->id}:initial", null, 2); // first usage figures
                }
                if ($account->service_id) {
                    $service = Service::query()->find($account->service_id);
                    if ($service) {
                        app(Fulfilment::class)->adapterCompleted($service, $account->panel_username.'@'.HostingServer::query()->whereKey($account->hosting_server_id)->value('hostname'), $account->primary_domain);
                    }
                }
                break;
            case 'suspend':
                $account->forceFill(['status' => 'suspended', 'suspended_at' => $now, 'panel_confirmed_at' => $now, 'status_message' => null])->save();
                break;
            case 'unsuspend':
                $account->forceFill(['status' => 'active', 'suspended_at' => null, 'panel_confirmed_at' => $now, 'status_message' => null])->save();
                break;
            case 'terminate':
                $account->forceFill(['status' => 'terminated', 'terminated_at' => $now, 'panel_confirmed_at' => $now, 'status_message' => null])->save();
                if ($account->service_id) {
                    DB::table('services')->where('id', $account->service_id)->whereNot('status', 'terminated')->update(['status' => 'terminated', 'terminated_at' => $now, 'updated_at' => $now]);
                }
                break;
            case 'change_package':
                $account->forceFill(['package_ref' => $p['package'], 'hosting_package_id' => $p['hosting_package_id'] ?? $account->hosting_package_id,
                    'limits' => $p['limits'] ?? $account->limits, 'panel_confirmed_at' => $now])->save();
                break;
            case 'set_limits':
                $account->forceFill(['limits' => array_merge((array) $account->limits, (array) $p['limits'])])->save();
                break;
            case 'sync':
                $patch = ['usage_synced_at' => $now];
                if ($account->status === 'pending') { // an existing panel account being linked by staff
                    $patch += ($result['exists'] ?? false)
                        ? ['status' => ($result['suspended'] ?? null) === true ? 'suspended' : 'active', 'panel_confirmed_at' => $now, 'package_ref' => $result['package'] ?? $account->package_ref,
                            'usage' => $result['usage'] ?? $account->usage, 'status_message' => null]
                        : ['status' => 'failed', 'status_message' => 'The panel has no account with this username.'];
                    $account->forceFill($patch)->save();
                    break;
                }
                if (! ($result['exists'] ?? true)) {
                    $patch['status_message'] = 'The panel no longer lists this account.';
                } else {
                    $patch['status_message'] = null;
                    if (is_array($result['usage'] ?? null)) {
                        $patch['usage'] = $result['usage'];
                    }
                    if (($result['suspended'] ?? null) === true && $account->status === 'active') {
                        $patch['status'] = 'suspended';
                        $patch['suspended_at'] = $now;
                    } elseif (($result['suspended'] ?? null) === false && $account->status === 'suspended') {
                        $patch['status'] = 'active';
                        $patch['suspended_at'] = null;
                    }
                }
                $account->forceFill($patch)->save();
                break;
        }
    }

    private function failed(HostingOperation $op, ?HostingAccount $account, string $error, string $kind): void
    {
        $delays = (array) config('nelsis.hosting.retry_delays', [30, 120, 600, 1800, 7200]);
        if ($kind === 'transient' && $op->attempts < $op->max_attempts) {
            $delay = (int) ($delays[min($op->attempts - 1, count($delays) - 1)] ?? 600);
            $op->forceFill(['status' => 'retrying', 'error' => $error, 'error_kind' => $kind, 'next_attempt_at' => now()->addSeconds($delay)])->save();
            RunHostingOperation::dispatch($op->id)->delay(now()->addSeconds($delay));

            return;
        }
        DB::transaction(function () use ($op, $account, $error, $kind) {
            $op->forceFill(['status' => $kind === 'transient' ? 'dead' : 'failed', 'error' => $error, 'error_kind' => $kind, 'secrets' => null, 'finished_at' => now()])->save();
            $p = (array) $op->params;
            $this->finishJob($p, 'failed', $error);
            if ($op->action === 'migrate_create') {
                $this->migrationStep($p['migration_id'] ?? null, 'create_target', 'failed', $error);

                return;
            }
            if (! $account) {
                return;
            }
            if ($op->action === 'create') {
                $account->forceFill(['status' => 'failed', 'status_message' => $error])->save();
                if ($account->service_id && $service = Service::query()->find($account->service_id)) {
                    app(Fulfilment::class)->adapterFailed($service, 'The control panel did not create the account: '.$error);
                }
            } elseif (in_array($op->action, self::LIFECYCLE, true) || $op->action === 'sync') {
                $account->forceFill(['status_message' => ucfirst(str_replace('_', ' ', $op->action)).' failed: '.$error])->save();
            }
        });
    }

    /** @param array<string, mixed> $p */
    private function finishJob(array $p, string $status, ?string $error): void
    {
        if (! empty($p['provisioning_job_id'])) {
            ProvisioningJob::query()->whereKey($p['provisioning_job_id'])->where('status', 'running')
                ->update(['status' => $status, 'error' => $error, 'finished_at' => now(), 'updated_at' => now()]);
        }
    }

    /** @param array<string, mixed> $data */
    private function migrationStep(?string $migrationId, string $step, string $status, ?string $note, array $data = []): void
    {
        $m = $migrationId ? HostingMigration::query()->lockForUpdate()->find($migrationId) : null;
        if (! $m) {
            return;
        }
        $steps = array_map(fn ($s) => $s['key'] === $step ? array_merge($s, ['status' => $status, 'at' => now()->toIso8601String(), 'note' => $note], $data) : $s, $m->steps);
        $m->forceFill(['steps' => $steps, 'status' => $status === 'failed' ? 'failed' : ($step === 'create_target' ? 'copying_data' : $m->status)])->save();
    }
}

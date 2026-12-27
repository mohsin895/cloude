<?php

declare(strict_types=1);

namespace App\Modules\Compute\Providers;

use Illuminate\Http\Client\Response;

/**
 * Virtualizor Admin API (https://host:4085/index.php?act=...&api=json&apikey=...&apipass=...). Only the
 * calls Virtualizor documents with their parameters are used: vs&action=start|stop|restart|poweroff,
 * vs&suspend / unsuspend / delete, and vs_status for the power read-back.
 *
 * Not offered (see docs/compute/providers.md): create (addvs's full parameter table could not be
 * confirmed, so staff link a VPS that already exists), resize, rebuild/reinstall, snapshots, backups,
 * firewall, rDNS, console. Credentials travel in the query string by Virtualizor's design, so every
 * request log row is redacted (apikey, apipass) before it is stored.
 *
 * Every Virtualizor call is synchronous: there is no task to wait for. Completion is confirmed by
 * reading the VPS's state back; a response we cannot parse leaves the power state "unknown", and the
 * runner then hands the operation to staff instead of calling it done.
 */
final class VirtualizorAdapter extends BaseAdapter
{
    protected function name(): string
    {
        return 'Virtualizor';
    }

    public function capabilities(): array
    {
        return array_merge(array_fill_keys(self::FEATURES, false), [
            'start' => true, 'stop' => true, 'force_stop' => true, 'reboot' => true, 'suspend' => true, 'terminate' => true,
        ]);
    }

    /** @param array<string, mixed> $query @param array<string, mixed>|null $form */
    private function call(string $act, array $query = [], ?array $form = null): Response
    {
        $q = array_merge(['act' => $act, 'api' => 'json', 'apikey' => $this->cred('api_key'), 'apipass' => $this->cred('api_pass')], $query);
        $r = (new ProviderHttp($this->account, ''))->request($form === null ? 'GET' : 'POST', '/index.php', $q, null, $form);
        if ($r->status() >= 400) {
            throw ComputeException::permanent('Virtualizor refused the request.', $r->status());
        }
        $err = $r->json('error');
        if ($err) {
            $msg = is_array($err) ? (string) (reset($err) ?: 'The request was refused.') : (string) $err;
            throw ComputeException::permanent($msg, $r->status());
        }

        return $r;
    }

    public function verify(): array
    {
        $r = $this->call('listvs', ['reslen' => 1]);

        return ['version' => (string) ($r->json('version') ?? ''), 'detail' => 'Admin API reachable'];
    }

    public function info(ServerRef $ref): ?array
    {
        $r = $this->call('vs', ['vs_status' => [$ref->ref]]);
        $raw = $r->json('status.'.$ref->ref) ?? $r->json('vs_status.'.$ref->ref);
        $code = is_array($raw) ? ($raw['status'] ?? null) : $raw;
        $known = $code !== null && is_numeric($code);
        if ($raw === null && $r->json('done') === false) {
            return null;
        }
        $code = $known ? (int) $code : null;

        return ['power' => $code === 1 ? 'running' : ($code === 0 || $code === 2 ? 'stopped' : 'unknown'), 'state' => $code === null ? 'unknown' : ['off', 'on', 'suspended'][$code] ?? 'unknown',
            'suspended' => $code === null ? null : $code === 2, 'rescue' => null, 'locked' => null, 'ipv4' => [], 'ipv6' => [], 'vcpu' => null, 'ram_mb' => null, 'disk_gb' => null, 'node' => null, 'name' => null];
    }

    public function task(ServerRef $ref, string $task): array
    {
        return ['state' => 'success'];
    }

    public function plan(string $action, StepContext $c): array
    {
        return match ($action) {
            'start' => ['start'], 'stop' => ['stop'], 'force_stop' => ['poweroff'], 'reboot' => ['restart'],
            'suspend' => ['suspend'], 'unsuspend' => ['unsuspend'], 'terminate' => ['delete'],
            default => $this->no(str_replace('_', ' ', $action)),
        };
    }

    public function step(string $step, StepContext $c): StepResult
    {
        $id = $c->ref->ref;
        $ok = function (Response $r): StepResult {
            $done = $r->json('done');
            if ($done === false || $done === 0 || $done === '0') {
                throw ComputeException::permanent('Virtualizor did not confirm the action.');
            }

            return StepResult::done();
        };

        return match ($step) {
            'start', 'stop', 'restart', 'poweroff' => $ok($this->call('vs', ['action' => $step, 'vpsid' => $id])),
            'suspend' => $ok($this->call('vs', ['suspend' => $id], ['suspend_reason' => 'Suspended by Nelsis Cloud billing'])),
            'unsuspend' => $ok($this->call('vs', ['unsuspend' => $id])),
            'delete' => $ok($this->call('vs', ['delete' => $id])),
            default => throw ComputeException::config("Unknown step {$step}."),
        };
    }
}

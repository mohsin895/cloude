<?php

declare(strict_types=1);

namespace App\Modules\Compute\Providers;

use Illuminate\Http\Client\Response;

/**
 * SolusVM 2 (https://host/api/v1), "Authorization: Bearer <token>". Endpoints and bodies were confirmed
 * against SolusVM's published OpenAPI document; its TaskResource has no documented status list, so a
 * task counts as finished only once finished_at is set, and as failed when status is "failed".
 *
 * Offered: create (synchronous, then read back), power, suspend/resume, reinstall, password reset,
 * resize (plan change), rescue (boot_mode=rescue + restart), snapshots (create only), backups (create,
 * restore, delete), SSH keys, terminate. Snapshot delete/restore, firewall, reverse DNS and console
 * (vnc_up is raw VNC) are not offered: either not confirmed in the document or not safe to proxy.
 */
final class SolusVmAdapter extends BaseAdapter
{
    protected function name(): string
    {
        return 'SolusVM';
    }

    public function capabilities(): array
    {
        return array_merge(array_fill_keys(self::FEATURES, false), [
            'create' => true, 'start' => true, 'stop' => true, 'force_stop' => true, 'reboot' => true, 'hard_reboot' => true, 'reinstall' => true, 'rescue' => true, 'resize' => true,
            'snapshot' => true, 'backup' => true, 'backup_delete' => true, 'backup_restore' => true, 'metrics' => false, 'suspend' => true, 'terminate' => true, 'ssh_keys' => true, 'ipv6' => true,
        ]);
    }

    /** @param array<string, mixed> $query @param array<string, mixed>|null $json */
    private function call(string $method, string $path, array $query = [], ?array $json = null, bool $allow404 = false): Response
    {
        $r = (new ProviderHttp($this->account, ''))->request($method, '/api/v1'.$path, $query, $json, null, ['Authorization' => 'Bearer '.$this->cred('api_token'), 'Accept' => 'application/json']);
        if ($r->status() === 404 && $allow404) {
            return $r;
        }
        if ($r->status() >= 400) {
            $msg = (string) ($r->json('message') ?? 'The request was refused.');
            if ($r->status() === 409 || $r->status() === 423) {
                throw ComputeException::transient($msg, $r->status());
            }
            throw ComputeException::permanent($msg, $r->status());
        }

        return $r;
    }

    public function verify(): array
    {
        $r = $this->call('GET', '/servers', ['per_page' => 1]);

        return ['version' => 'API v1', 'detail' => ((int) ($r->json('meta.total') ?? 0)).' server(s) visible to this token'];
    }

    public function findByName(string $name): ?array
    {
        $r = $this->call('GET', '/servers', ['search' => $name, 'per_page' => 50]);
        foreach ((array) $r->json('data') as $s) {
            if (($s['name'] ?? null) === $name) {
                return ['ref' => (string) $s['id']];
            }
        }

        return null;
    }

    public function info(ServerRef $ref): ?array
    {
        $r = $this->call('GET', '/servers/'.rawurlencode($ref->ref), [], null, true);
        if ($r->status() === 404) {
            return null;
        }
        $s = (array) $r->json('data');
        $status = (string) ($s['real_status'] ?? $s['status'] ?? 'unknown');
        $v4 = $v6 = [];
        foreach ((array) ($s['ip_addresses'] ?? []) as $k => $group) {
            foreach ((array) (is_array($group) && array_is_list($group) ? $group : [$group]) as $ip) {
                $addr = is_array($ip) ? (string) ($ip['ip'] ?? $ip['address'] ?? '') : (string) $ip;
                if ($addr === '') {
                    continue;
                }
                (str_contains($addr, ':') || $k === 'ipv6') ? $v6[] = $addr : $v4[] = $addr;
            }
        }
        $spec = (array) ($s['specifications'] ?? []);

        return ['power' => $status === 'started' ? 'running' : ($status === 'stopped' ? 'stopped' : 'unknown'), 'state' => $status, 'suspended' => isset($s['is_suspended']) ? (bool) $s['is_suspended'] : null,
            'rescue' => isset($s['boot_mode']) ? $s['boot_mode'] === 'rescue' : null, 'locked' => isset($s['is_processing']) ? (bool) $s['is_processing'] : null,
            'ipv4' => $v4, 'ipv6' => $v6, 'vcpu' => isset($spec['vcpu']) ? (int) $spec['vcpu'] : null, 'ram_mb' => isset($spec['ram']) ? (int) round($spec['ram'] / 1048576) : null,
            'disk_gb' => isset($spec['disk']) ? (int) $spec['disk'] : null, 'node' => null, 'name' => $s['name'] ?? null];
    }

    public function task(ServerRef $ref, string $task): array
    {
        $t = (array) $this->call('GET', '/tasks/'.rawurlencode($task))->json('data');
        $failed = ($t['status'] ?? '') === 'failed';
        if (! empty($t['finished_at']) || $failed) {
            return $failed ? ['state' => 'failed', 'message' => (string) ($t['output'] ?? 'The SolusVM task failed.')] : ['state' => 'success'];
        }

        return ['state' => 'running'];
    }

    public function plan(string $action, StepContext $c): array
    {
        return match ($action) {
            'create' => ['create'],
            'start' => ['start'], 'stop' => ['stop'], 'force_stop' => ['stop_force'], 'reboot' => ['restart'], 'hard_reboot' => ['restart_force'],
            'reinstall' => ['reinstall'], 'rescue_on' => ['boot_rescue', 'restart_force'], 'rescue_off' => ['boot_disk', 'restart_force'],
            'resize' => ['resize'], 'snapshot_create' => ['snapshot'], 'backup_create' => ['backup'], 'backup_delete' => ['backup_delete'], 'backup_restore' => ['backup_restore'],
            'suspend' => ['suspend'], 'unsuspend' => ['resume'], 'terminate' => ['delete'],
            default => $this->no(str_replace('_', ' ', $action)),
        };
    }

    public function step(string $step, StepContext $c): StepResult
    {
        $id = rawurlencode($c->ref->ref);
        $task = fn (Response $r): StepResult => StepResult::task((string) ($r->json('data.id') ?? throw ComputeException::permanent('SolusVM returned no task id.')));
        $p = $c->params;

        switch ($step) {
            case 'create':
                $s = $c->spec ?? throw ComputeException::permanent('No build specification.');
                $body = array_filter(['name' => $s->name, 'plan' => (int) $s->plan, 'location' => $s->location !== null ? (int) $s->location : null, 'os' => (int) $s->image,
                    'ssh_keys' => array_map('intval', $s->sshKeyRefs) ?: null, 'description' => 'Nelsis Cloud '.$s->label, 'additional_ipv6_count' => $s->ipv6 ? 1 : null,
                    'user_data' => null], fn ($v) => $v !== null);
                $r = $this->call('POST', '/servers', [], $body);

                return new StepResult(null, ['ref' => (string) ($r->json('data.id') ?? throw ComputeException::permanent('SolusVM returned no server id.'))], ($r->json('data.password') ?: null));
            case 'start':
                return $task($this->call('POST', "/servers/{$id}/start"));
            case 'stop':
                return $task($this->call('POST', "/servers/{$id}/stop", [], ['force' => false]));
            case 'stop_force':
                return $task($this->call('POST', "/servers/{$id}/stop", [], ['force' => true]));
            case 'restart':
                return $task($this->call('POST', "/servers/{$id}/restart", [], ['force' => false]));
            case 'restart_force':
                return $task($this->call('POST', "/servers/{$id}/restart", [], ['force' => true]));
            case 'suspend':
                return $task($this->call('POST', "/servers/{$id}/suspend"));
            case 'resume':
                return $task($this->call('POST', "/servers/{$id}/resume"));
            case 'reinstall':
                $this->call('POST', "/servers/{$id}/reinstall", [], array_filter(['os' => (int) $p['image'], 'ssh_keys' => array_map('intval', (array) ($p['ssh_key_refs'] ?? [])) ?: null]));
                $pw = $this->call('POST', "/servers/{$id}/reset_password");

                return new StepResult(null, [], (string) ($pw->json('data.password') ?? '') ?: null);
            case 'boot_rescue':
                $this->call('PATCH', "/servers/{$id}", [], ['boot_mode' => 'rescue']);

                return StepResult::done();
            case 'boot_disk':
                $this->call('PATCH', "/servers/{$id}", [], ['boot_mode' => 'disk']);

                return StepResult::done();
            case 'resize':
                return $task($this->call('POST', "/servers/{$id}/resize", [], ['plan_id' => (int) $p['plan'], 'preserve_disk' => true]));
            case 'snapshot':
                $r = $this->call('POST', "/servers/{$id}/snapshots", [], ['name' => (string) $p['name']]);

                return StepResult::done([], ['snapshot_ref' => (string) ($r->json('data.id') ?? '')]);
            case 'backup':
                $r = $this->call('POST', "/servers/{$id}/backups");

                return StepResult::done([], ['backup_ref' => (string) ($r->json('data.id') ?? '')]);
            case 'backup_delete':
                $this->call('DELETE', '/backups/'.rawurlencode((string) $p['backup_ref']), [], null, true);

                return StepResult::done();
            case 'backup_restore':
                return $task($this->call('POST', '/backups/'.rawurlencode((string) $p['backup_ref']).'/restore'));
            case 'delete':
                $r = $this->call('DELETE', "/servers/{$id}", [], null, true);

                return $r->status() === 404 || ! $r->json('data.id') ? StepResult::done() : $task($r);
        }

        throw ComputeException::config("Unknown step {$step}.");
    }

    public function registerSshKey(string $name, string $publicKey): string
    {
        $r = $this->call('POST', '/account/ssh_keys', [], ['name' => $name, 'body' => trim($publicKey)]);

        return (string) ($r->json('data.id') ?? throw ComputeException::permanent('SolusVM returned no key id.'));
    }
}

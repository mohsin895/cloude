<?php

declare(strict_types=1);

namespace App\Modules\Compute\Providers;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;

/**
 * Hetzner Cloud API v1 (https://api.hetzner.cloud/v1), bearer token. Endpoints and request bodies were
 * confirmed against the official hcloud-python client; action, error and RateLimit-* formats against
 * the published OpenAPI document (docs/compute/providers.md). Every change returns an action id that
 * task() polls ("a:<id>").
 *
 * Hetzner has no "suspend": a billing suspension powers the server off. Firewalls are allow-lists on
 * inbound traffic. Rebuild cannot inject SSH keys, so keys travel as cloud-init user data.
 */
final class HetznerCloudAdapter extends BaseAdapter
{
    protected function name(): string
    {
        return 'Hetzner Cloud';
    }

    public function capabilities(): array
    {
        return array_merge(array_fill_keys(self::FEATURES, false), [
            'create' => true, 'start' => true, 'stop' => true, 'force_stop' => true, 'reboot' => true, 'hard_reboot' => true, 'reinstall' => true, 'rescue' => true, 'resize' => true,
            'snapshot' => true, 'snapshot_delete' => true, 'snapshot_restore' => true, 'backup_restore' => true, 'auto_backup' => true, 'firewall' => true, 'rdns' => true,
            'metrics' => true, 'bandwidth' => true, 'console' => true, 'suspend' => true, 'terminate' => true, 'ssh_keys' => true, 'images' => true, 'ipv6' => true,
        ]);
    }

    private function http(): ProviderHttp
    {
        return new ProviderHttp($this->account, 'https://api.hetzner.cloud');
    }

    /** @param array<string, mixed> $query @param array<string, mixed>|null $json */
    private function call(string $method, string $path, array $query = [], ?array $json = null, bool $allow404 = false): Response
    {
        $r = $this->http()->request($method, '/v1'.$path, $query, $json, null, ['Authorization' => 'Bearer '.$this->cred('api_token')]);
        if ($r->status() === 404 && $allow404) {
            return $r;
        }
        if ($r->status() >= 400) {
            $err = (array) ($r->json('error') ?? []);
            $msg = (string) ($err['message'] ?? 'The request was refused.');
            if (($err['code'] ?? '') === 'locked' || $r->status() === 423) {
                throw ComputeException::transient('The server is busy with another change: '.$msg, $r->status());
            }
            throw ComputeException::permanent($msg, $r->status());
        }

        return $r;
    }

    public function verify(): array
    {
        $r = $this->call('GET', '/locations', ['per_page' => 50]);

        return ['version' => 'API v1', 'detail' => count((array) $r->json('locations')).' locations visible'];
    }

    public function findByName(string $name): ?array
    {
        $s = ((array) $this->call('GET', '/servers', ['name' => $name])->json('servers'))[0] ?? null;

        return $s ? ['ref' => (string) $s['id']] : null;
    }

    public function info(ServerRef $ref): ?array
    {
        $r = $this->call('GET', '/servers/'.rawurlencode($ref->ref), [], null, true);
        if ($r->status() === 404) {
            return null;
        }
        $s = (array) $r->json('server');
        $net = (array) ($s['public_net'] ?? []);
        $v6 = (string) ($net['ipv6']['ip'] ?? '');
        $status = (string) ($s['status'] ?? 'unknown');

        return [
            'power' => $status === 'running' ? 'running' : ($status === 'off' ? 'stopped' : 'unknown'), 'state' => $status, 'suspended' => null,
            'rescue' => isset($s['rescue_enabled']) ? (bool) $s['rescue_enabled'] : null, 'locked' => isset($s['locked']) ? (bool) $s['locked'] : null,
            'ipv4' => array_values(array_filter([(string) ($net['ipv4']['ip'] ?? '')])), 'ipv6' => $v6 !== '' ? [preg_replace('#::/\d+$#', '::1', $v6) ?? $v6] : [],
            'vcpu' => isset($s['server_type']['cores']) ? (int) $s['server_type']['cores'] : null,
            'ram_mb' => isset($s['server_type']['memory']) ? (int) round(((float) $s['server_type']['memory']) * 1024) : null,
            'disk_gb' => isset($s['server_type']['disk']) ? (int) $s['server_type']['disk'] : null, 'node' => null, 'name' => $s['name'] ?? null,
            'traffic_in_bytes' => isset($s['ingoing_traffic']) ? (int) $s['ingoing_traffic'] : null, 'traffic_out_bytes' => isset($s['outgoing_traffic']) ? (int) $s['outgoing_traffic'] : null,
        ];
    }

    public function task(ServerRef $ref, string $task): array
    {
        $a = (array) $this->call('GET', '/actions/'.rawurlencode(substr($task, 2)))->json('action');
        $status = (string) ($a['status'] ?? 'running');

        return match ($status) {
            'success' => ['state' => 'success'],
            'error' => ['state' => 'failed', 'message' => (string) ($a['error']['message'] ?? 'The action failed.')],
            default => ['state' => 'running'],
        };
    }

    public function plan(string $action, StepContext $c): array
    {
        return match ($action) {
            'create' => ['create'],
            'start' => ['poweron'], 'stop' => ['shutdown'], 'force_stop' => ['poweroff'], 'reboot' => ['reboot'], 'hard_reboot' => ['reset'],
            'reinstall' => ['rebuild'], 'rescue_on' => ['rescue_enable', 'reset'], 'rescue_off' => ['rescue_disable'],
            'resize' => ['shutdown_if_running', 'change_type', 'poweron_if_was_running'],
            'snapshot_create' => ['snapshot'], 'snapshot_delete' => ['delete_image'], 'snapshot_restore', 'backup_restore' => ['rebuild_from_image'],
            'auto_backup_on' => ['backup_enable'], 'auto_backup_off' => ['backup_disable'],
            'firewall' => ['firewall'], 'rdns' => ['rdns'], 'suspend' => ['poweroff'], 'unsuspend' => ['poweron'], 'terminate' => ['delete'],
            default => $this->no(str_replace('_', ' ', $action)),
        };
    }

    public function step(string $step, StepContext $c): StepResult
    {
        $id = rawurlencode($c->ref->ref);
        $act = fn (string $name, ?array $body = null): array => (array) $this->call('POST', "/servers/{$id}/actions/{$name}", [], $body ?? [])->json();
        $task = fn (array $json, array $state = [], ?string $password = null, array $result = []): StepResult => StepResult::task('a:'.($json['action']['id'] ?? ''), $state, $password, $result);
        $p = $c->params;

        switch ($step) {
            case 'create':
                $spec = $c->spec ?? throw ComputeException::permanent('No build specification.');
                $body = ['name' => $spec->name, 'server_type' => $spec->plan, 'image' => $spec->image, 'start_after_create' => true,
                    'public_net' => ['enable_ipv4' => true, 'enable_ipv6' => $spec->ipv6], 'labels' => ['nelsis-server' => (string) $spec->label]];
                if ($spec->location) {
                    $body['location'] = $spec->location;
                }
                if ($spec->sshKeyRefs) {
                    $body['ssh_keys'] = array_map(fn ($k) => ctype_digit($k) ? (int) $k : $k, $spec->sshKeyRefs);
                }
                $j = (array) $this->call('POST', '/servers', [], $body)->json();
                $sid = (string) ($j['server']['id'] ?? throw ComputeException::permanent('Hetzner did not return a server id.'));

                return StepResult::task('a:'.($j['action']['id'] ?? ''), ['ref' => $sid], isset($j['root_password']) ? (string) $j['root_password'] : null);
            case 'poweron':
                return $task($act('poweron'));
            case 'shutdown':
                return $task($act('shutdown'));
            case 'poweroff':
                return $task($act('poweroff'));
            case 'reboot':
                return $task($act('reboot'));
            case 'reset':
                return $task($act('reset'));
            case 'shutdown_if_running':
                $running = ($c->info['power'] ?? 'unknown') === 'running';

                return $running ? $task($act('shutdown'), ['was_running' => true]) : StepResult::done(['was_running' => false]);
            case 'poweron_if_was_running':
                return $c->was('was_running') ? $task($act('poweron')) : StepResult::done();
            case 'change_type':
                $type = (string) ($p['plan'] ?? throw ComputeException::permanent('No target server type.'));

                return $task($act('change_type', ['server_type' => $type, 'upgrade_disk' => (bool) ($p['upgrade_disk'] ?? true)]));
            case 'rebuild':
                $j = $act('rebuild', array_filter(['image' => (string) $p['image'], 'user_data' => $this->cloudInit((array) ($p['ssh_public_keys'] ?? []))]));

                return $task($j, [], isset($j['root_password']) ? (string) $j['root_password'] : null);
            case 'rebuild_from_image':
                return $task($act('rebuild', ['image' => (string) $p['snapshot_ref']]));
            case 'rescue_enable':
                $body = ['type' => 'linux64'];
                if (! empty($p['ssh_key_refs'])) {
                    $body['ssh_keys'] = array_map(fn ($k) => ctype_digit((string) $k) ? (int) $k : $k, (array) $p['ssh_key_refs']);
                }
                $j = $act('enable_rescue', $body);

                return $task($j, [], isset($j['root_password']) ? (string) $j['root_password'] : null);
            case 'rescue_disable':
                return $task($act('disable_rescue'));
            case 'snapshot':
                $j = (array) $this->call('POST', "/servers/{$id}/actions/create_image", [], ['type' => 'snapshot', 'description' => (string) $p['name']])->json();

                return $task($j, [], null, ['snapshot_ref' => (string) ($j['image']['id'] ?? '')]);
            case 'delete_image':
                $this->call('DELETE', '/images/'.rawurlencode((string) $p['snapshot_ref']), [], null, true);

                return StepResult::done();
            case 'backup_enable':
                return $task($act('enable_backup'));
            case 'backup_disable':
                return $task($act('disable_backup'));
            case 'rdns':
                return $task($act('change_dns_ptr', ['ip' => (string) $p['ip'], 'dns_ptr' => $p['ptr'] ?? null]));
            case 'firewall':
                return $this->firewall($c);
            case 'delete':
                $r = $this->call('DELETE', "/servers/{$id}", [], null, true);
                if ($r->status() === 404) {
                    return StepResult::done();
                }

                return $task((array) $r->json());
        }

        throw ComputeException::config("Unknown step {$step}.");
    }

    private function firewall(StepContext $c): StepResult
    {
        $rules = array_map(fn (array $r) => array_filter([
            'direction' => 'in', 'protocol' => $r['protocol'], 'port' => in_array($r['protocol'], ['tcp', 'udp'], true) ? ($r['port'] ?? null) : null,
            'source_ips' => $r['cidrs'], 'description' => $r['description'] ?? null,
        ], fn ($v) => $v !== null), (array) ($c->params['rules'] ?? []));
        $existing = $c->params['firewall_ref'] ?? null;
        if ($existing) {
            $j = (array) $this->call('POST', '/firewalls/'.rawurlencode((string) $existing).'/actions/set_rules', [], ['rules' => $rules])->json();
            $a = $j['actions'][0]['id'] ?? null;

            return $a ? StepResult::task('a:'.$a, [], null, ['provider_info' => ['firewall_ref' => (string) $existing]]) : StepResult::done([], ['provider_info' => ['firewall_ref' => (string) $existing]]);
        }
        $j = (array) $this->call('POST', '/firewalls', [], ['name' => 'nelsis-'.substr((string) ($c->params['server_id'] ?? $c->ref->ref), -12).'-'.$c->ref->ref, 'rules' => $rules,
            'apply_to' => [['type' => 'server', 'server' => ['id' => (int) $c->ref->ref]]]])->json();
        $fid = (string) ($j['firewall']['id'] ?? throw ComputeException::permanent('Hetzner did not return a firewall id.'));
        $a = $j['actions'][0]['id'] ?? null;

        return $a ? StepResult::task('a:'.$a, [], null, ['provider_info' => ['firewall_ref' => $fid]]) : StepResult::done([], ['provider_info' => ['firewall_ref' => $fid]]);
    }

    /** @param list<string> $keys */
    private function cloudInit(array $keys): ?string
    {
        if ($keys === []) {
            return null;
        }

        return "#cloud-config\nssh_authorized_keys:\n".implode("\n", array_map(fn ($k) => '  - '.json_encode(trim($k), JSON_UNESCAPED_SLASHES), $keys))."\n";
    }

    public function backups(ServerRef $ref): array
    {
        $imgs = (array) $this->call('GET', '/images', ['type' => 'backup', 'bound_to' => $ref->ref, 'per_page' => 50])->json('images');

        return array_map(fn ($i) => ['ref' => (string) $i['id'], 'name' => (string) ($i['description'] ?? 'backup'), 'size_gb' => isset($i['image_size']) ? (float) $i['image_size'] : null, 'created_at' => $i['created'] ?? null], $imgs);
    }

    public function metrics(ServerRef $ref, CarbonImmutable $since): array
    {
        $end = CarbonImmutable::now();
        $step = max(60, (int) ceil(max(60, $end->diffInSeconds($since)) / 200));
        $m = (array) $this->call('GET', '/servers/'.rawurlencode($ref->ref).'/metrics', ['type' => 'cpu,disk,network', 'start' => $since->toIso8601String(), 'end' => $end->toIso8601String(), 'step' => $step])->json('metrics');
        $series = (array) ($m['time_series'] ?? []);
        $rows = [];
        $take = function (string $key, string $field, float $scale = 1.0) use ($series, &$rows): void {
            foreach ((array) ($series[$key]['values'] ?? []) as $pair) {
                $t = (int) $pair[0];
                $rows[$t][$field] = (float) $pair[1] * $scale;
            }
        };
        $realStep = (int) ($m['step'] ?? $step);
        $take('cpu', 'cpu_pct');
        $take('network.0.bandwidth.in', 'net_in_bytes', $realStep);
        $take('network.0.bandwidth.out', 'net_out_bytes', $realStep);
        $take('disk.0.bandwidth.read', 'disk_read_bytes', $realStep);
        $take('disk.0.bandwidth.write', 'disk_write_bytes', $realStep);
        ksort($rows);

        return array_values(array_map(fn ($t, $v) => ['at' => CarbonImmutable::createFromTimestampUTC($t)->toIso8601String(), 'interval' => $realStep,
            'cpu_pct' => isset($v['cpu_pct']) ? round(min(100, max(0, $v['cpu_pct'])), 2) : null, 'mem_used_mb' => null, 'mem_total_mb' => null,
            'disk_read_bytes' => isset($v['disk_read_bytes']) ? (int) $v['disk_read_bytes'] : null, 'disk_write_bytes' => isset($v['disk_write_bytes']) ? (int) $v['disk_write_bytes'] : null,
            'net_in_bytes' => isset($v['net_in_bytes']) ? (int) $v['net_in_bytes'] : null, 'net_out_bytes' => isset($v['net_out_bytes']) ? (int) $v['net_out_bytes'] : null], array_keys($rows), $rows));
    }

    public function console(ServerRef $ref): array
    {
        $j = (array) $this->call('POST', '/servers/'.rawurlencode($ref->ref).'/actions/request_console', [], [])->json();

        return ['kind' => 'vnc_websocket', 'url' => (string) ($j['wss_url'] ?? throw ComputeException::permanent('No console URL returned.')), 'password' => $j['password'] ?? null, 'expires_in' => 120];
    }

    public function registerSshKey(string $name, string $publicKey): string
    {
        $r = $this->http()->request('POST', '/v1/ssh_keys', [], ['name' => $name, 'public_key' => trim($publicKey)], null, ['Authorization' => 'Bearer '.$this->cred('api_token')]);
        if ($r->status() < 300) {
            return (string) $r->json('ssh_key.id');
        }
        if (($r->json('error.code') ?? '') === 'uniqueness_error') { // the same key (or name) is already there: reuse it by fingerprint
            $parts = explode(' ', trim($publicKey));
            $raw = base64_decode($parts[1] ?? '', true) ?: '';
            $fp = implode(':', str_split(md5($raw), 2));
            $existing = ((array) $this->call('GET', '/ssh_keys', ['fingerprint' => $fp])->json('ssh_keys'))[0] ?? null;
            if ($existing) {
                return (string) $existing['id'];
            }
        }
        throw ComputeException::permanent((string) ($r->json('error.message') ?? 'The SSH key was refused.'), $r->status());
    }

    public function images(): array
    {
        $out = [];
        for ($page = 1; $page <= 4; $page++) {
            $j = (array) $this->call('GET', '/images', ['type' => 'system', 'status' => 'available', 'architecture' => 'x86', 'per_page' => 50, 'page' => $page])->json();
            foreach ((array) ($j['images'] ?? []) as $i) {
                $out[] = ['ref' => (string) $i['name'], 'name' => (string) ($i['description'] ?? $i['name']), 'family' => ($i['os_flavor'] ?? '') === 'windows' ? 'windows' : 'linux',
                    'version' => $i['os_version'] ?? null, 'min_disk_gb' => isset($i['disk_size']) ? (int) $i['disk_size'] : null];
            }
            if (empty($j['meta']['pagination']['next_page'])) {
                break;
            }
        }

        return $out;
    }
}

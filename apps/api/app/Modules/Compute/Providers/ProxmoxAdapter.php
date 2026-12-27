<?php

declare(strict_types=1);

namespace App\Modules\Compute\Providers;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Response;

/**
 * Proxmox VE (https://host:8006/api2/json) with an API token: "Authorization: PVEAPIToken=USER@REALM!TOKENID=SECRET".
 * Paths and parameters were confirmed against Proxmox's own source (qemu-server, pve-manager, pve-firewall,
 * pve-storage) and the PVE API wiki; see docs/compute/providers.md. Power, clone, config, resize,
 * snapshot, vzdump and storage calls return a task id (UPID) that task() reads from /nodes/{node}/tasks.
 *
 * Servers are full clones of a cloud-init template (os_templates.provider_ref = template vmid, or
 * "node:vmid"). IP addresses come from DHCP (or the profile's ipconfig0) and are read back through the
 * QEMU guest agent. GPUs are PCI resource mappings (PVE 8) attached as hostpci devices.
 * Not offered: rescue mode, reverse DNS (outside a hypervisor), console (needs a WebSocket proxy we do not run).
 */
final class ProxmoxAdapter extends BaseAdapter
{
    protected function name(): string
    {
        return 'Proxmox VE';
    }

    public function capabilities(): array
    {
        return array_merge(array_fill_keys(self::FEATURES, false), [
            'create' => true, 'start' => true, 'stop' => true, 'force_stop' => true, 'reboot' => true, 'hard_reboot' => true, 'reinstall' => true, 'resize' => true,
            'snapshot' => true, 'snapshot_delete' => true, 'snapshot_restore' => true, 'backup' => true, 'backup_delete' => true, 'backup_restore' => true,
            'firewall' => true, 'metrics' => true, 'bandwidth' => true, 'suspend' => true, 'terminate' => true, 'ssh_keys' => true, 'gpu' => true, 'images' => true, 'ipv6' => true,
        ]);
    }

    private function http(): ProviderHttp
    {
        return new ProviderHttp($this->account, '');
    }

    /** @param array<string, mixed> $query @param array<string, mixed>|null $form */
    private function call(string $method, string $path, array $query = [], ?array $form = null, bool $allowMissing = false): Response
    {
        $auth = 'PVEAPIToken='.$this->cred('token_id').'='.$this->cred('token_secret');
        $r = $this->http()->request($method, '/api2/json'.$path, $query, null, $form, ['Authorization' => $auth], null, [500, 501]);
        if ($r->status() >= 400) {
            $msg = (string) ($r->json('message') ?? ($r->json('errors') ? json_encode($r->json('errors')) : 'The request was refused.'));
            $msg = trim(preg_replace('/\s+/', ' ', $msg) ?? $msg);
            if ($allowMissing && preg_match('/does not exist|no such|not found/i', $msg)) {
                return $r;
            }
            if (preg_match('/timeout|locked|temporarily|try again|connection refused|no quorum/i', $msg)) {
                throw ComputeException::transient($msg, $r->status());
            }
            throw ComputeException::permanent($msg, $r->status());
        }

        return $r;
    }

    private function node(?ServerRef $ref = null, ?ServerSpec $spec = null): string
    {
        $n = $ref?->node ?: $spec?->node ?: (string) ($this->setting('node') ?? '');
        if ($n === '') {
            throw ComputeException::config('No Proxmox node is set on this provider account (settings.node).');
        }

        return $n;
    }

    public function verify(): array
    {
        $v = (array) $this->call('GET', '/version')->json('data');
        $nodes = count((array) $this->call('GET', '/nodes')->json('data'));

        return ['version' => (string) ($v['version'] ?? ''), 'detail' => "{$nodes} node(s) visible to this token"];
    }

    public function reserveRef(): string
    {
        return (string) $this->call('GET', '/cluster/nextid')->json('data');
    }

    public function findByName(string $name): ?array
    {
        foreach ((array) $this->call('GET', '/cluster/resources', ['type' => 'vm'])->json('data') as $vm) {
            if (($vm['name'] ?? null) === $name && ($vm['type'] ?? 'qemu') === 'qemu' && empty($vm['template'])) {
                return ['ref' => (string) $vm['vmid'], 'node' => (string) ($vm['node'] ?? '')];
            }
        }

        return null;
    }

    public function info(ServerRef $ref): ?array
    {
        $vm = null;
        foreach ((array) $this->call('GET', '/cluster/resources', ['type' => 'vm'])->json('data') as $row) {
            if ((string) ($row['vmid'] ?? '') === $ref->ref && ($row['type'] ?? 'qemu') === 'qemu') {
                $vm = $row;
                break;
            }
        }
        if (! $vm) {
            return null;
        }
        $node = (string) ($vm['node'] ?? $ref->node);
        $running = ($vm['status'] ?? '') === 'running';
        $v4 = $v6 = [];
        if ($running) {
            $agent = $this->call('GET', "/nodes/{$node}/qemu/{$ref->ref}/agent/network-get-interfaces", [], null, true);
            foreach ($agent->status() < 400 ? (array) $agent->json('data.result') : [] as $if) {
                if (($if['name'] ?? '') === 'lo') {
                    continue;
                }
                foreach ((array) ($if['ip-addresses'] ?? []) as $a) {
                    $ip = (string) ($a['ip-address'] ?? '');
                    if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_NO_PRIV_RANGE) && ! $this->privateOk($ip)) {
                        continue;
                    }
                    if (str_starts_with(strtolower($ip), 'fe80:')) {
                        continue;
                    }
                    ($a['ip-address-type'] ?? '') === 'ipv6' ? $v6[] = $ip : $v4[] = $ip;
                }
            }
        }

        return ['power' => $running ? 'running' : (($vm['status'] ?? '') === 'stopped' ? 'stopped' : 'unknown'), 'state' => (string) ($vm['status'] ?? 'unknown'), 'suspended' => null, 'rescue' => null,
            'locked' => isset($vm['lock']) ? true : false, 'ipv4' => array_values(array_unique($v4)), 'ipv6' => array_values(array_unique($v6)),
            'vcpu' => isset($vm['maxcpu']) ? (int) $vm['maxcpu'] : null, 'ram_mb' => isset($vm['maxmem']) ? (int) round($vm['maxmem'] / 1048576) : null,
            'disk_gb' => isset($vm['maxdisk']) ? (int) round($vm['maxdisk'] / 1073741824) : null, 'node' => $node, 'name' => $vm['name'] ?? null];
    }

    /** Provider-assigned private addresses are legitimate for guests behind NAT; only loopback is excluded above. */
    private function privateOk(string $ip): bool
    {
        return (bool) filter_var($ip, FILTER_VALIDATE_IP) && ! str_starts_with($ip, '127.') && $ip !== '::1';
    }

    public function task(ServerRef $ref, string $task): array
    {
        $node = explode(':', $task)[1] ?? $this->node($ref);
        $d = (array) $this->call('GET', "/nodes/{$node}/tasks/".rawurlencode($task).'/status')->json('data');
        if (($d['status'] ?? 'running') !== 'stopped') {
            return ['state' => 'running'];
        }
        $exit = (string) ($d['exitstatus'] ?? '');

        return $exit === 'OK' || str_starts_with($exit, 'WARNINGS') ? ['state' => 'success'] : ['state' => 'failed', 'message' => $exit !== '' ? $exit : 'The Proxmox task failed.'];
    }

    public function plan(string $action, StepContext $c): array
    {
        return match ($action) {
            'create' => ['clone', 'configure', 'resize_disk', 'start'],
            'start' => ['start'], 'stop' => ['shutdown'], 'force_stop' => ['stop_now'], 'reboot' => ['reboot'], 'hard_reboot' => ['reset'],
            'reinstall' => ['stop_if_running', 'destroy', 'clone', 'configure', 'resize_disk', 'start'],
            'resize' => ['stop_if_running', 'set_resources', 'resize_disk', 'start_if_was_running'],
            'snapshot_create' => ['snapshot'], 'snapshot_delete' => ['snapshot_delete'], 'snapshot_restore' => ['stop_if_running', 'rollback', 'start_if_was_running'],
            'backup_create' => ['vzdump', 'vzdump_resolve'], 'backup_delete' => ['backup_delete'], 'backup_restore' => ['stop_if_running', 'restore', 'start_if_was_running'],
            'firewall' => ['firewall'], 'gpu_attach' => ['stop_if_running', 'hostpci_set', 'start_if_was_running'], 'gpu_detach' => ['stop_if_running', 'hostpci_unset', 'start_if_was_running'],
            'suspend' => ['stop_now'], 'unsuspend' => ['start'], 'terminate' => ['stop_if_running', 'destroy'],
            default => $this->no(str_replace('_', ' ', $action)),
        };
    }

    public function step(string $step, StepContext $c): StepResult
    {
        $ref = $c->ref;
        $vmid = (string) ($c->state['ref'] ?? $ref->ref);
        $node = (string) ($c->state['node'] ?? $this->node($ref, $c->spec));
        $q = "/nodes/{$node}/qemu/{$vmid}";
        $upid = fn (Response $r, array $state = [], array $result = []): StepResult => StepResult::task((string) $r->json('data'), $state, null, $result);
        $running = ($c->info['power'] ?? 'unknown') === 'running';

        switch ($step) {
            case 'clone':
                $s = $c->spec ?? throw ComputeException::permanent('No build specification.');
                $vmid = (string) ($s->vmid ?? throw ComputeException::permanent('No VM id was reserved.'));
                $node = $this->node(null, $s);
                [$tnode, $tvmid] = str_contains((string) $s->image, ':') ? explode(':', (string) $s->image, 2) : [$node, (string) $s->image];
                $form = array_filter(['newid' => $vmid, 'name' => $s->name, 'full' => 1, 'target' => $tnode !== $node ? $node : null, 'storage' => $this->setting('storage'), 'pool' => $this->setting('pool')]);

                return $upid($this->call('POST', "/nodes/{$tnode}/qemu/{$tvmid}/clone", [], $form), ['ref' => $vmid, 'node' => $node]);
            case 'configure':
                return $this->configure($c, $node, $vmid);
            case 'resize_disk':
                $target = (int) ($c->spec->diskGb ?? $c->params['disk_gb'] ?? 0);
                $disk = (string) ($c->spec?->profile['disk'] ?? $c->params['disk'] ?? $this->setting('disk', 'scsi0'));
                $cfg = (array) $this->call('GET', "{$q}/config")->json('data');
                $cur = preg_match('/size=(\d+)([MGT])/', (string) ($cfg[$disk] ?? ''), $m) ? (int) round((int) $m[1] * ['M' => 1 / 1024, 'G' => 1, 'T' => 1024][$m[2]]) : 0;
                if ($target > 0 && $target > $cur) {
                    $this->call('PUT', "{$q}/resize", [], ['disk' => $disk, 'size' => $target.'G']);
                }

                return StepResult::done();
            case 'start':
                return $upid($this->call('POST', "{$q}/status/start"));
            case 'start_if_was_running':
                return $c->was('was_running') ? $upid($this->call('POST', "{$q}/status/start")) : StepResult::done();
            case 'shutdown':
                return $upid($this->call('POST', "{$q}/status/shutdown", [], ['timeout' => 120]));
            case 'stop_now':
                return $upid($this->call('POST', "{$q}/status/stop"));
            case 'reboot':
                return $upid($this->call('POST', "{$q}/status/reboot", [], ['timeout' => 120]));
            case 'reset':
                return $upid($this->call('POST', "{$q}/status/reset"));
            case 'stop_if_running':
                return $running ? $upid($this->call('POST', "{$q}/status/shutdown", [], ['timeout' => 60, 'forceStop' => 1]), ['was_running' => true]) : StepResult::done(['was_running' => false]);
            case 'destroy':
                if ($c->info === null && ! empty($c->state['destroyed'])) {
                    return StepResult::done();
                }
                $r = $this->call('DELETE', $q, ['purge' => 1, 'destroy-unreferenced-disks' => 1], null, true);

                return $r->status() >= 400 ? StepResult::done() : $upid($r, ['destroyed' => true]);
            case 'set_resources':
                $form = array_filter(['cores' => $c->params['vcpu'] ?? null, 'memory' => $c->params['ram_mb'] ?? null]);
                if ($form) {
                    $this->call('PUT', "{$q}/config", [], $form);
                }

                return StepResult::done();
            case 'snapshot':
                return $upid($this->call('POST', "{$q}/snapshot", [], ['snapname' => (string) $c->params['name'], 'description' => 'Nelsis Cloud snapshot']), [], ['snapshot_ref' => (string) $c->params['name']]);
            case 'snapshot_delete':
                return $upid($this->call('DELETE', "{$q}/snapshot/".rawurlencode((string) $c->params['snapshot_ref'])));
            case 'rollback':
                return $upid($this->call('POST', "{$q}/snapshot/".rawurlencode((string) $c->params['snapshot_ref']).'/rollback'));
            case 'vzdump':
                $storage = (string) ($this->setting('backup_storage') ?? throw ComputeException::config('No backup storage is set on this provider account (settings.backup_storage).'));

                return $upid($this->call('POST', "/nodes/{$node}/vzdump", [], ['vmid' => $vmid, 'storage' => $storage, 'mode' => 'snapshot', 'compress' => 'zstd']));
            case 'vzdump_resolve':
                $storage = (string) $this->setting('backup_storage');
                $items = (array) $this->call('GET', "/nodes/{$node}/storage/".rawurlencode($storage).'/content', ['content' => 'backup', 'vmid' => $vmid])->json('data');
                usort($items, fn ($a, $b) => ($b['ctime'] ?? 0) <=> ($a['ctime'] ?? 0));
                $latest = $items[0] ?? throw ComputeException::permanent('The backup finished but is not listed in the backup storage.');

                return StepResult::done([], ['backup_ref' => (string) $latest['volid'], 'size_gb' => isset($latest['size']) ? round($latest['size'] / 1073741824, 2) : null]);
            case 'backup_delete':
                $storage = (string) ($this->setting('backup_storage') ?? '');
                $r = $this->call('DELETE', "/nodes/{$node}/storage/".rawurlencode($storage).'/content/'.rawurlencode((string) $c->params['backup_ref']), [], null, true);

                return $r->status() >= 400 ? StepResult::done() : $upid($r);
            case 'restore':
                return $upid($this->call('POST', "/nodes/{$node}/qemu", [], array_filter(['vmid' => $vmid, 'archive' => (string) $c->params['backup_ref'], 'force' => 1, 'storage' => $this->setting('storage')])));
            case 'firewall':
                return $this->firewall($q, (array) ($c->params['rules'] ?? []));
            case 'hostpci_set':
                $cfg = (array) $this->call('GET', "{$q}/config")->json('data');
                $dev = (string) $c->params['device_ref'];
                for ($i = 0; $i < 16; $i++) {
                    if (! isset($cfg["hostpci{$i}"])) {
                        $this->call('PUT', "{$q}/config", [], ["hostpci{$i}" => "mapping={$dev},pcie=1"]);

                        return StepResult::done();
                    }
                    if (str_contains((string) $cfg["hostpci{$i}"], "mapping={$dev}")) {
                        return StepResult::done();
                    }
                }
                throw ComputeException::permanent('No free PCI slot for another GPU.');
            case 'hostpci_unset':
                $cfg = (array) $this->call('GET', "{$q}/config")->json('data');
                foreach ($cfg as $k => $v) {
                    if (str_starts_with((string) $k, 'hostpci') && str_contains((string) $v, 'mapping='.$c->params['device_ref'])) {
                        $this->call('PUT', "{$q}/config", [], ['delete' => $k]);
                    }
                }

                return StepResult::done();
        }

        throw ComputeException::config("Unknown step {$step}.");
    }

    private function configure(StepContext $c, string $node, string $vmid): StepResult
    {
        $s = $c->spec ?? throw ComputeException::permanent('No build specification.');
        $q = "/nodes/{$node}/qemu/{$vmid}";
        $cfg = (array) $this->call('GET', "{$q}/config")->json('data');
        $form = ['cores' => $s->vcpu, 'memory' => $s->ramMb, 'sockets' => 1, 'agent' => 1, 'onboot' => 1, 'tags' => 'nelsis',
            'description' => 'Nelsis Cloud server '.$s->label, 'ipconfig0' => (string) ($s->profile['ipconfig0'] ?? 'ip=dhcp,ip6=auto')];
        if ($s->sshPublicKeys) {
            $form['sshkeys'] = rawurlencode(implode("\n", $s->sshPublicKeys));
        }
        if ($ns = $this->setting('nameserver')) {
            $form['nameserver'] = (string) $ns;
        }
        if ($u = ($s->profile['ciuser'] ?? $this->setting('ciuser'))) {
            $form['ciuser'] = (string) $u;
        }
        if (isset($cfg['net0']) && ! str_contains((string) $cfg['net0'], 'firewall=')) {
            $form['net0'] = $cfg['net0'].',firewall=1'; // per-NIC switch for the VM firewall
        }
        foreach (array_values($s->gpu) as $i => $g) {
            $form["hostpci{$i}"] = 'mapping='.$g['ref'].',pcie=1';
        }
        $this->call('PUT', "{$q}/config", [], $form);

        return StepResult::done();
    }

    /** @param list<array<string, mixed>> $rules inbound allow rules; everything else inbound is dropped */
    private function firewall(string $q, array $rules): StepResult
    {
        $this->call('PUT', "{$q}/firewall/options", [], ['enable' => 1, 'policy_in' => 'DROP', 'policy_out' => 'ACCEPT']);
        $existing = (array) $this->call('GET', "{$q}/firewall/rules")->json('data');
        $positions = array_map(fn ($r) => (int) $r['pos'], $existing);
        rsort($positions);
        foreach ($positions as $pos) {
            $this->call('DELETE', "{$q}/firewall/rules/{$pos}");
        }
        foreach ($rules as $r) {
            foreach ($r['cidrs'] as $cidr) {
                $form = array_filter(['type' => 'in', 'action' => 'ACCEPT', 'enable' => 1, 'proto' => $r['protocol'], 'dport' => $r['port'] ?? null,
                    'source' => in_array($cidr, ['0.0.0.0/0', '::/0'], true) ? null : $cidr, 'comment' => substr((string) ($r['description'] ?? ''), 0, 60)], fn ($v) => $v !== null && $v !== '');
                $this->call('POST', "{$q}/firewall/rules", [], $form);
            }
        }

        return StepResult::done();
    }

    public function metrics(ServerRef $ref, CarbonImmutable $since): array
    {
        $node = $this->node($ref);
        $rows = (array) $this->call('GET', "/nodes/{$node}/qemu/{$ref->ref}/rrddata", ['timeframe' => 'hour', 'cf' => 'AVERAGE'])->json('data');
        $out = [];
        foreach ($rows as $r) {
            $t = (int) ($r['time'] ?? 0);
            if ($t <= $since->getTimestamp() || ! isset($r['cpu'])) {
                continue;
            }
            $out[] = ['at' => CarbonImmutable::createFromTimestampUTC($t)->toIso8601String(), 'interval' => 60, 'cpu_pct' => round(((float) $r['cpu']) * 100, 2),
                'mem_used_mb' => isset($r['mem']) ? (int) round($r['mem'] / 1048576) : null, 'mem_total_mb' => isset($r['maxmem']) ? (int) round($r['maxmem'] / 1048576) : null,
                'disk_read_bytes' => isset($r['diskread']) ? (int) ($r['diskread'] * 60) : null, 'disk_write_bytes' => isset($r['diskwrite']) ? (int) ($r['diskwrite'] * 60) : null,
                'net_in_bytes' => isset($r['netin']) ? (int) ($r['netin'] * 60) : null, 'net_out_bytes' => isset($r['netout']) ? (int) ($r['netout'] * 60) : null];
        }

        return $out;
    }

    /** Proxmox injects public keys through cloud-init at build time; there is nothing to register. */
    public function registerSshKey(string $name, string $publicKey): string
    {
        return 'inline';
    }

    public function images(): array
    {
        $out = [];
        foreach ((array) $this->call('GET', '/cluster/resources', ['type' => 'vm'])->json('data') as $vm) {
            if (! empty($vm['template']) && ($vm['type'] ?? 'qemu') === 'qemu') {
                $out[] = ['ref' => $vm['node'].':'.$vm['vmid'], 'name' => (string) ($vm['name'] ?? 'template '.$vm['vmid']), 'family' => 'linux', 'version' => null,
                    'min_disk_gb' => isset($vm['maxdisk']) ? (int) round($vm['maxdisk'] / 1073741824) : null];
            }
        }

        return $out;
    }
}

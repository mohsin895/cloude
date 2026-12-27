<?php

/*
 * A stand-in for a Proxmox VE API (https://pve.proxmox.com/pve-docs/api-viewer/), for the end-to-end suite only
 * (php -S 127.0.0.1:8007 router.php). It implements just the endpoints ProxmoxAdapter calls, with Proxmox's
 * {"data": ...} envelope, checks the "PVEAPIToken=user!id=secret" header, and keeps state in a JSON file.
 * Every task finishes instantly. Nothing here is used outside e2e, and it proves our request contract only,
 * not that a real Proxmox accepts it.
 */

declare(strict_types=1);

const TOKEN = 'PVEAPIToken=root@pam!nelsis=E2E-PVE-SECRET-0123456789';
const NODE = 'pve1';
$file = sys_get_temp_dir().'/nelsis-fake-proxmox.json';
$s = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
$s ??= ['vms' => ['9000' => ['vmid' => 9000, 'name' => 'ubuntu-2404-cloudinit', 'template' => 1, 'status' => 'stopped', 'cfg' => ['scsi0' => 'local-lvm:base-9000-disk-0,size=10G', 'net0' => 'virtio=BC:24:11:00:00:01,bridge=vmbr0']]], 'log' => []];

header('Content-Type: application/json');
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? (function_exists('getallheaders') ? (getallheaders()['Authorization'] ?? '') : '');
if ($auth !== TOKEN) {
    http_response_code(401);
    echo json_encode(['data' => null, 'message' => 'authentication failure']);
    exit;
}
$method = $_SERVER['REQUEST_METHOD'];
$path = (string) preg_replace('#^/api2/json#', '', (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
$form = [];
parse_str(file_get_contents('php://input') ?: '', $form);
$q = $_GET;
$save = function () use (&$s, $file) { file_put_contents($file, json_encode($s)); };
$out = fn ($d) => print json_encode(['data' => $d]);
$fail = function (int $code, string $msg) { http_response_code($code); echo json_encode(['data' => null, 'message' => $msg]); exit; };
$upid = function (string $type, string $vmid) use (&$s, $save) {
    $id = 'UPID:'.NODE.':0000'.dechex(count($s['log'])).':00000000:'.strtoupper(dechex(time())).':'.$type.':'.$vmid.':root@pam!nelsis:';
    $s['log'][] = $type.' '.$vmid;
    $save();

    return $id;
};
$size = fn (array $vm) => preg_match('/size=(\d+)G/', (string) ($vm['cfg']['scsi0'] ?? ''), $m) ? (int) $m[1] : 0;

if ($path === '/version') { $out(['version' => '8.2.4 (e2e fake)', 'release' => '8.2']); exit; }
if ($path === '/nodes') { $out([['node' => NODE, 'status' => 'online']]); exit; }
if ($path === '/cluster/nextid') { $out((string) (max(array_map('intval', array_keys($s['vms']))) + 1)); exit; }
if ($path === '/cluster/resources') {
    $rows = [];
    foreach ($s['vms'] as $vm) {
        $row = ['id' => 'qemu/'.$vm['vmid'], 'type' => 'qemu', 'vmid' => $vm['vmid'], 'node' => NODE, 'name' => $vm['name'], 'status' => $vm['status'], 'maxcpu' => (int) ($vm['cfg']['cores'] ?? 1),
            'maxmem' => (int) ($vm['cfg']['memory'] ?? 512) * 1048576, 'maxdisk' => $size($vm) * 1073741824];
        if (! empty($vm['template'])) { $row['template'] = 1; }
        $rows[] = $row;
    }
    $out($rows);
    exit;
}
if (preg_match('#^/nodes/([^/]+)/tasks/([^/]+)/status$#', $path)) { $out(['status' => 'stopped', 'exitstatus' => 'OK']); exit; }

// ---- /nodes/{node}/qemu/{vmid}/... ----------------------------------------------------------------------
if (preg_match('#^/nodes/[^/]+/qemu/(\d+)/clone$#', $path, $m) && $method === 'POST') {
    $src = $s['vms'][$m[1]] ?? $fail(500, 'Configuration file does not exist');
    $new = (string) ($form['newid'] ?? '');
    if ($new === '' || isset($s['vms'][$new])) { $fail(500, "VM {$new} already exists"); }
    unset($src['template']);
    $s['vms'][$new] = ['vmid' => (int) $new, 'name' => $form['name'] ?? "vm{$new}", 'status' => 'stopped', 'cfg' => $src['cfg'], 'snapshots' => [], 'fw' => [], 'ip' => '203.0.113.'.(10 + (int) $new % 200)];
    $out($upid('qmclone', $new));
    exit;
}
if (preg_match('#^/nodes/[^/]+/qemu/(\d+)(/.*)?$#', $path, $m)) {
    $id = $m[1];
    $sub = $m[2] ?? '';
    if (! isset($s['vms'][$id])) { $fail(500, "Configuration file 'nodes/".NODE."/qemu-server/{$id}.conf' does not exist"); }
    $vm = &$s['vms'][$id];
    if ($sub === '' && $method === 'DELETE') { unset($vm); unset($s['vms'][$id]); $out($upid('qmdestroy', $id)); exit; }
    if ($sub === '/config' && $method === 'GET') { $out($vm['cfg']); exit; }
    if ($sub === '/config' && $method === 'PUT') {
        foreach ($form as $k => $v) {
            if ($k === 'delete') { unset($vm['cfg'][$v]); } else { $vm['cfg'][$k] = $v; }
        }
        $save();
        $out(null);
        exit;
    }
    if ($sub === '/resize' && $method === 'PUT') { $vm['cfg']['scsi0'] = preg_replace('/size=\d+[MGT]/', 'size='.(string) $form['size'], (string) $vm['cfg']['scsi0']); $save(); $out(null); exit; }
    if (preg_match('#^/status/(start|stop|shutdown|reboot|reset)$#', $sub, $mm) && $method === 'POST') {
        $vm['status'] = in_array($mm[1], ['stop', 'shutdown'], true) ? 'stopped' : 'running';
        $out($upid('qm'.$mm[1], $id));
        exit;
    }
    if ($sub === '/agent/network-get-interfaces') {
        if ($vm['status'] !== 'running') { $fail(500, 'QEMU guest agent is not running'); }
        $out(['result' => [['name' => 'lo', 'ip-addresses' => [['ip-address' => '127.0.0.1', 'ip-address-type' => 'ipv4']]], ['name' => 'eth0', 'ip-addresses' => [['ip-address' => $vm['ip'], 'ip-address-type' => 'ipv4'], ['ip-address' => 'fe80::1', 'ip-address-type' => 'ipv6']]]]]);
        exit;
    }
    if ($sub === '/snapshot' && $method === 'POST') { $vm['snapshots'][] = (string) $form['snapname']; $out($upid('qmsnapshot', $id)); exit; }
    if (preg_match('#^/snapshot/([^/]+)(/rollback)?$#', $sub, $mm)) {
        if (! in_array($mm[1], $vm['snapshots'] ?? [], true)) { $fail(500, 'snapshot does not exist'); }
        if (empty($mm[2])) { $vm['snapshots'] = array_values(array_diff($vm['snapshots'], [$mm[1]])); }
        $out($upid($mm[2] ?? '' ? 'qmrollback' : 'qmdelsnapshot', $id));
        exit;
    }
    if ($sub === '/firewall/options' && $method === 'PUT') { $vm['fw_options'] = $form; $save(); $out(null); exit; }
    if ($sub === '/firewall/rules' && $method === 'GET') { $out(array_map(fn ($r, $i) => ['pos' => $i] + $r, $vm['fw'] ?? [], array_keys($vm['fw'] ?? []))); exit; }
    if ($sub === '/firewall/rules' && $method === 'POST') { $vm['fw'][] = $form; $save(); $out(null); exit; }
    if (preg_match('#^/firewall/rules/(\d+)$#', $sub, $mm) && $method === 'DELETE') { array_splice($vm['fw'], (int) $mm[1], 1); $save(); $out(null); exit; }
    if ($sub === '/rrddata') {
        $rows = [];
        for ($i = 0; $i < 10; $i++) {
            $rows[] = ['time' => time() - 600 + $i * 60, 'cpu' => 0.05 + $i / 200, 'mem' => 300 * 1048576, 'maxmem' => ((int) ($vm['cfg']['memory'] ?? 512)) * 1048576, 'netin' => 1000 + $i * 10, 'netout' => 2000 + $i * 10, 'diskread' => 10, 'diskwrite' => 20];
        }
        $out($rows);
        exit;
    }
}
$fail(501, "Method {$method} {$path} not implemented in the e2e fake");

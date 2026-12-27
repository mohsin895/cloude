<?php

/*
 * A stand-in for the Mailcow REST API (https://mailcow.docs.apiary.io / the OpenAPI document served by a Mailcow server), for the
 * end-to-end suite only (php -S 127.0.0.1:8009 router.php). It implements just the endpoints MailcowAdapter calls, checks the
 * X-API-Key header and keeps state in a JSON file. Like Mailcow it answers HTTP 200 with a list of {type, msg} items even when it
 * refuses a change. It proves our request contract only, not that a real Mailcow accepts it.
 */

declare(strict_types=1);

const KEY = 'E2E-MAILCOW-KEY-0123456789';
$file = sys_get_temp_dir().'/nelsis-fake-mailcow.json';
$s = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
$s ??= ['domains' => [], 'mailboxes' => [], 'dkim' => [], 'policies' => [], 'syncjobs' => [], 'seq' => 10, 'log' => []];
$save = function () use (&$s, $file) { file_put_contents($file, json_encode($s)); };

header('Content-Type: application/json');
$key = $_SERVER['HTTP_X_API_KEY'] ?? '';
if ($key !== KEY) {
    echo json_encode(['type' => 'error', 'msg' => 'authentication failed']);
    exit;
}
$method = $_SERVER['REQUEST_METHOD'];
$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$body = json_decode(file_get_contents('php://input') ?: 'null', true) ?? [];
if (! preg_match('#^/api/v1/(.+)$#', $path, $m)) {
    http_response_code(404);
    echo json_encode(['type' => 'error', 'msg' => 'not found']);
    exit;
}
$p = urldecode($m[1]);
$s['log'][] = "$method $p";
$ok = function (string $msg = 'ok') use (&$s, $save) { $save(); echo json_encode([['type' => 'success', 'log' => [], 'msg' => [$msg]]]); exit; };
$no = function (string $code) use (&$s, $save) { $save(); echo json_encode([['type' => 'danger', 'log' => [], 'msg' => [$code]]]); exit; };
$out = function ($data) use (&$s, $save) { $save(); echo json_encode($data === [] ? new stdClass : $data); exit; };

if ($method === 'GET') {
    if ($p === 'get/status/version') {
        $out(['version' => '2026-01-e2e']);
    }
    if ($p === 'get/domain/all') {
        $out(array_values($s['domains']));
    }
    if (preg_match('#^get/domain/([^/]+)$#', $p, $r)) {
        $d = $s['domains'][strtolower($r[1])] ?? null;
        if (! $d) {
            $out([]);
        }
        $boxes = array_filter($s['mailboxes'], fn ($b) => $b['domain'] === $d['domain_name']);
        $out($d + ['mboxes_in_domain' => count($boxes), 'quota_used_in_domain' => array_sum(array_map(fn ($b) => (int) $b['quota_used'], $boxes))]);
    }
    if (preg_match('#^get/dkim/([^/]+)$#', $p, $r)) {
        $out($s['dkim'][strtolower($r[1])] ?? []);
    }
    if (preg_match('#^get/mailbox/([^/]+)$#', $p, $r)) {
        $out($s['mailboxes'][strtolower($r[1])] ?? []);
    }
    if (preg_match('#^get/policy_(whitelist|blacklist)_domain/([^/]+)$#', $p, $r)) {
        $out(array_values(array_filter($s['policies'], fn ($x) => $x['domain'] === strtolower($r[2]) && $x['list'] === $r[1])));
    }
    if ($p === 'get/quarantine/all' || $p === 'get/mailq/all') {
        $out([]);
    }
    if ($p === 'get/syncjobs/all/no_log') {
        $out(array_values($s['syncjobs']));
    }
    $out([]);
}

// ---- changes (POST) -----------------------------------------------------------------------------------------
switch (true) {
    case $p === 'add/domain':
        $d = strtolower($body['domain'] ?? '');
        if (isset($s['domains'][$d])) {
            $no('object_exists');
        }
        $s['domains'][$d] = ['domain_name' => $d, 'active' => 1, 'quota' => $body['quota'] ?? 0, 'mailboxes' => $body['mailboxes'] ?? 0];
        $ok('domain_added');
    case $p === 'delete/domain':
        foreach ((array) $body as $d) {
            if (! isset($s['domains'][strtolower((string) $d)])) {
                $no('domain_not_found');
            }
            unset($s['domains'][strtolower((string) $d)]);
        }
        $ok('domain_removed');
    case $p === 'add/dkim':
        $d = strtolower((string) ($body['domains'] ?? ''));
        if (isset($s['dkim'][$d])) {
            $no('dkim_domain_or_sel_exists');
        }
        $pub = base64_encode(random_bytes(64));
        $sel = (string) ($body['dkim_selector'] ?? 'dkim');
        $s['dkim'][$d] = ['dkim_selector' => $sel, 'pubkey' => $pub, 'dkim_txt' => "v=DKIM1;k=rsa;t=s;s=email;p=$pub"];
        $ok('dkim_added');
    case $p === 'add/mailbox':
        $addr = strtolower($body['local_part'].'@'.$body['domain']);
        if (isset($s['mailboxes'][$addr])) {
            $no('object_exists');
        }
        if (! isset($s['domains'][strtolower((string) $body['domain'])])) {
            $no('domain_not_found');
        }
        if (strlen((string) $body['password']) < 8 || $body['password'] !== $body['password2']) {
            $no('password_complexity');
        }
        $s['mailboxes'][$addr] = ['username' => $addr, 'local_part' => $body['local_part'], 'domain' => strtolower((string) $body['domain']), 'name' => $body['name'] ?? '', 'active' => (int) $body['active'],
            'quota' => (int) $body['quota'] * 1048576, 'quota_used' => 0, 'messages' => 0, 'pw_len' => strlen((string) $body['password']), 'force_pw_update' => (int) ($body['force_pw_update'] ?? 0)];
        $ok('mailbox_added');
    case $p === 'edit/mailbox':
        foreach ((array) ($body['items'] ?? []) as $addr) {
            $addr = strtolower((string) $addr);
            if (! isset($s['mailboxes'][$addr])) {
                $no('access_denied');
            }
            $a = (array) ($body['attr'] ?? []);
            if (isset($a['active'])) {
                $s['mailboxes'][$addr]['active'] = (int) $a['active'];
            }
            if (isset($a['quota'])) {
                $s['mailboxes'][$addr]['quota'] = (int) $a['quota'] * 1048576;
            }
            if (isset($a['password'])) {
                if (strlen((string) $a['password']) < 8) {
                    $no('password_complexity');
                }
                $s['mailboxes'][$addr]['pw_len'] = strlen((string) $a['password']);
                $s['mailboxes'][$addr]['pw_changed'] = ($s['mailboxes'][$addr]['pw_changed'] ?? 0) + 1;
                $s['mailboxes'][$addr]['force_pw_update'] = (int) ($a['force_pw_update'] ?? 0);
            }
        }
        $ok('mailbox_modified');
    case $p === 'delete/mailbox':
        foreach ((array) $body as $addr) {
            if (! isset($s['mailboxes'][strtolower((string) $addr)])) {
                $no('mailbox_invalid');
            }
            unset($s['mailboxes'][strtolower((string) $addr)]);
        }
        $ok('mailbox_removed');
    case $p === 'edit/spam-score':
        $ok('spam_score_saved');
    case $p === 'add/domain-policy':
        $s['policies'][] = ['prefid' => (string) (++$s['seq']), 'domain' => strtolower((string) $body['domain']), 'list' => $body['object_list'], 'value' => strtolower((string) $body['object_from'])];
        $ok('policy_added');
    case $p === 'delete/domain-policy':
        $s['policies'] = array_values(array_filter($s['policies'], fn ($x) => ! in_array($x['prefid'], (array) ($body['items'] ?? []), true)));
        $ok('policy_removed');
    case $p === 'add/syncjob':
        $s['syncjobs'][] = ['id' => ++$s['seq'], 'user2' => strtolower((string) $body['username']), 'host1' => $body['host1'], 'user1' => $body['user1'], 'active' => 1, 'is_running' => 0, 'success' => 1, 'last_run' => null];
        $ok('syncjob_added');
    case $p === 'delete/syncjob':
        $s['syncjobs'] = array_values(array_filter($s['syncjobs'], fn ($j) => ! in_array((string) $j['id'], array_map('strval', (array) $body), true)));
        $ok('syncjob_removed');
}
http_response_code(404);
echo json_encode(['type' => 'error', 'msg' => 'not found']);

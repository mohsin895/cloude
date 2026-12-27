<?php

/*
 * A stand-in for the DNSimple v2 API (https://developer.dnsimple.com/v2/), for the end-to-end suite only
 * (php -S 127.0.0.1:8008 router.php). It implements just the endpoints DnsimpleAdapter calls, checks the
 * bearer token, and keeps state in a JSON file. Registrations complete at once. Nothing here is used outside
 * e2e, and it proves our request contract only, not that the real DNSimple accepts it.
 */

declare(strict_types=1);

const TOKEN = 'Bearer E2E-DNSIMPLE-TOKEN-0123456789';
const ACCT = '1010';
$file = sys_get_temp_dir().'/nelsis-fake-dnsimple.json';
$s = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
$s ??= ['domains' => [], 'contacts' => [], 'records' => [], 'seq' => 100, 'log' => []];
$save = function () use (&$s, $file) { file_put_contents($file, json_encode($s)); };

header('Content-Type: application/json');
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? (function_exists('getallheaders') ? (getallheaders()['Authorization'] ?? '') : '');
if ($auth !== TOKEN) {
    http_response_code(401);
    echo json_encode(['message' => 'Authentication failed']);
    exit;
}
$method = $_SERVER['REQUEST_METHOD'];
$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$body = json_decode(file_get_contents('php://input') ?: 'null', true) ?? [];
$out = function ($data, int $code = 200, array $extra = []) { http_response_code($code); echo json_encode(['data' => $data] + $extra); exit; };
$fail = function (int $code, string $msg) { http_response_code($code); echo json_encode(['message' => $msg]); exit; };

if (! preg_match('#^/v2/'.ACCT.'(/.*)$#', $path, $m)) {
    $fail(404, 'Not found');
}
$p = $m[1];
$s['log'][] = "$method $p";

if ($method === 'GET' && $p === '/domains') {
    $out(array_values($s['domains']), 200, ['pagination' => ['current_page' => 1, 'total_pages' => 1]]);
}
if (preg_match('#^/registrar/domains/([^/]+)/check$#', $p, $r)) {
    $taken = isset($s['domains'][$r[1]]) || str_starts_with($r[1], 'taken-');
    $out(['domain' => $r[1], 'available' => ! $taken, 'premium' => false]);
}
if (preg_match('#^/registrar/domains/([^/]+)/prices$#', $p, $r)) {
    $out(['domain' => $r[1], 'premium' => false, 'registration_price' => 11.5, 'renewal_price' => 12.5, 'transfer_price' => 11.5, 'restore_price' => 40]);
}
if ($method === 'POST' && $p === '/contacts') {
    $id = ++$s['seq'];
    $s['contacts'][$id] = $body;
    $save();
    $out(['id' => $id], 201);
}
if ($method === 'POST' && preg_match('#^/registrar/domains/([^/]+)/registrations$#', $p, $r)) {
    $d = $r[1];
    if (isset($s['domains'][$d])) {
        $fail(400, 'Domain already registered');
    }
    $id = ++$s['seq'];
    $s['domains'][$d] = ['id' => $id, 'name' => $d, 'state' => 'registered', 'auto_renew' => (bool) ($body['auto_renew'] ?? false), 'private_whois' => (bool) ($body['whois_privacy'] ?? false),
        'expires_at' => gmdate('c', strtotime('+'.(int) ($body['period'] ?? 1).' year')), 'ns' => ['ns1.dnsimple.com', 'ns2.dnsimple-edge.net', 'ns3.dnsimple.com', 'ns4.dnsimple-edge.org'], 'lock' => false, 'dnssec' => false];
    $s['records'][$d] = [['id' => ++$s['seq'], 'type' => 'NS', 'name' => '', 'content' => 'ns1.dnsimple.com', 'ttl' => 3600, 'priority' => null, 'system_record' => true],
        ['id' => ++$s['seq'], 'type' => 'NS', 'name' => '', 'content' => 'ns2.dnsimple-edge.net', 'ttl' => 3600, 'priority' => null, 'system_record' => true]];
    $save();
    $out(['id' => $id, 'state' => 'registering'], 201);
}
if (preg_match('#^/(?:registrar/)?domains/([^/]+)(?:/(.*))?$#', $p, $r) && isset($r[1])) {
    $d = $r[1];
    $sub = $r[2] ?? '';
    $dom = &$s['domains'][$d];
    if (! isset($dom) && $sub !== 'check' && $sub !== 'prices') {
        $fail(404, "Domain `$d` not found");
    }
    switch ($sub) {
        case '':
            if ($method === 'GET') {
                $out(array_diff_key($dom, ['ns' => 1, 'lock' => 1, 'dnssec' => 1]));
            }
            break;
        case 'delegation':
            if ($method === 'GET') {
                $out($dom['ns']);
            }
            if ($method === 'PUT') {
                $dom['ns'] = array_values($body);
                $save();
                $out($dom['ns']);
            }
            break;
        case 'auto_renewal':
            $dom['auto_renew'] = $method === 'PUT';
            $save();
            $out(null, 204);
        // no break
        case 'whois_privacy':
            $dom['private_whois'] = $method === 'PUT';
            $save();
            $out(['enabled' => $dom['private_whois']]);
        // no break
        case 'transfer_lock':
            $dom['lock'] = $method === 'POST';
            $save();
            $out(['enabled' => $dom['lock']]);
        // no break
        case 'renewals':
            $dom['expires_at'] = gmdate('c', strtotime($dom['expires_at'].' +'.(int) ($body['period'] ?? 1).' year'));
            $save();
            $out(['id' => ++$s['seq'], 'state' => 'renewing'], 201);
        // no break
        case 'dnssec':
            if ($method === 'GET') {
                $out(['enabled' => $dom['dnssec']]);
            }
            $dom['dnssec'] = $method === 'POST';
            $save();
            $out(['enabled' => $dom['dnssec']]);
        // no break
        case 'authorize_transfer_out':
            $out(null, 204);
    }
}
if (preg_match('#^/zones/([^/]+)/records(?:/(\d+))?$#', $p, $r)) {
    $z = $r[1];
    $id = isset($r[2]) ? (int) $r[2] : null;
    $recs = &$s['records'][$z];
    $recs ??= [];
    if ($method === 'GET') {
        $out($recs, 200, ['pagination' => ['current_page' => 1, 'total_pages' => 1]]);
    }
    if ($method === 'POST') {
        $rec = ['id' => ++$s['seq'], 'type' => $body['type'], 'name' => $body['name'] ?? '', 'content' => $body['content'], 'ttl' => $body['ttl'] ?? 3600, 'priority' => $body['priority'] ?? null, 'system_record' => false];
        $recs[] = $rec;
        $save();
        $out($rec, 201);
    }
    foreach ($recs as $i => $x) {
        if ($x['id'] === $id) {
            if ($method === 'PATCH') {
                $recs[$i] = array_merge($x, array_intersect_key($body, array_flip(['type', 'name', 'content', 'ttl', 'priority'])));
                $save();
                $out($recs[$i]);
            }
            if ($method === 'DELETE') {
                array_splice($recs, $i, 1);
                $save();
                $out(null, 204);
            }
        }
    }
    $fail(404, 'Record not found');
}
$fail(404, 'Not found');

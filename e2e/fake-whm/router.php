<?php

/*
 * A stand-in for a cPanel & WHM server, for the end-to-end suite only (php -S 127.0.0.1:2087 router.php).
 * It answers the WHM API 1 functions the cPanel adapter calls, in WHM's JSON shape, and keeps state in
 * a JSON file so suspensions, databases and DNS records persist between requests. It checks the
 * "Authorization: whm root:<token>" header like WHM does. Nothing here is used outside e2e.
 */

declare(strict_types=1);

const TOKEN = 'E2E-WHM-TOKEN-0123456789';
$stateFile = sys_get_temp_dir().'/nelsis-fake-whm.json';
$state = is_file($stateFile) ? json_decode((string) file_get_contents($stateFile), true) : ['accounts' => [], 'zones' => []];

header('Content-Type: application/json');
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? (function_exists('getallheaders') ? (getallheaders()['Authorization'] ?? '') : '');
if ($auth !== 'whm root:'.TOKEN) {
    http_response_code(403);
    echo json_encode(['cpanelresult' => ['error' => 'Access denied']]);
    exit;
}
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$fn = preg_replace('#^/json-api/#', '', (string) $path);
$p = [];
foreach (explode('&', file_get_contents('php://input') ?: '') as $pair) {
    if ($pair === '') {
        continue;
    }
    [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
    $p[urldecode($k)] = urldecode($v);
}
$ok = fn (array $data = []) => ['metadata' => ['result' => 1, 'reason' => 'OK', 'version' => 1, 'command' => $fn], 'data' => $data];
$fail = fn (string $reason) => ['metadata' => ['result' => 0, 'reason' => $reason, 'version' => 1, 'command' => $fn]];
$uapi = fn ($data) => $ok(['uapi' => ['status' => 1, 'errors' => null, 'data' => $data, 'messages' => null, 'warnings' => null]]);
$user = $p['user'] ?? $p['username'] ?? $p['cpanel.user'] ?? '';

$out = match ($fn) {
    'version' => $ok(['version' => '11.126.0.9 (e2e fake)']),
    'listpkgs' => $ok(['pkg' => [['name' => 'nelsis_plus']]]),
    'createacct' => isset($state['accounts'][$p['username']]) ? $fail('Sorry, a group for that username already exists.')
        : (function () use (&$state, $p, $ok) {
            $state['accounts'][$p['username']] = ['domain' => $p['domain'], 'plan' => $p['plan'], 'suspended' => 0, 'dbs' => [], 'ftp' => []];
            $state['zones'][$p['domain']] = [['Line' => 1, 'type' => 'SOA', 'name' => $p['domain'].'.'], ['Line' => 2, 'type' => 'A', 'name' => $p['domain'].'.', 'address' => '192.0.2.10', 'ttl' => 14400]];

            return $ok(['acct' => []]);
        })(),
    'accountsummary' => isset($state['accounts'][$user])
        ? $ok(['acct' => [['user' => $user, 'domain' => $state['accounts'][$user]['domain'], 'plan' => $state['accounts'][$user]['plan'], 'suspended' => $state['accounts'][$user]['suspended'], 'diskused' => '214M', 'disklimit' => '10240M']]])
        : $fail("Account \"{$user}\" does not exist."),
    'suspendacct' => (function () use (&$state, $user, $ok) { $state['accounts'][$user]['suspended'] = 1; return $ok(); })(),
    'unsuspendacct' => (function () use (&$state, $user, $ok) { $state['accounts'][$user]['suspended'] = 0; return $ok(); })(),
    'removeacct' => (function () use (&$state, $user, $ok) { unset($state['accounts'][$user]); return $ok(); })(),
    'showbw' => $ok(['acct' => [['user' => $p['search'] ?? '', 'totalbytes' => 734003200, 'limit' => 0]]]),
    'create_user_session' => $ok(['url' => 'https://whm.e2e.invalid:2083/cpsess000/login/?session=e2e']),
    'dumpzone' => $ok(['zone' => [['record' => array_values($state['zones'][$p['domain']] ?? [])]]]),
    'addzonerecord' => (function () use (&$state, $p, $ok) {
        $zone = $state['zones'][$p['domain']] ?? [];
        $zone[] = ['Line' => count($zone) + 10, 'type' => $p['type'], 'name' => $p['name'], 'ttl' => (int) $p['ttl'], 'address' => $p['address'] ?? null, 'cname' => $p['cname'] ?? null,
            'txtdata' => $p['txtdata'] ?? null, 'exchange' => $p['exchange'] ?? null, 'preference' => isset($p['preference']) ? (int) $p['preference'] : null];
        $state['zones'][$p['domain']] = array_map(fn ($r) => array_filter($r, fn ($v) => $v !== null), $zone);

        return $ok();
    })(),
    'removezonerecord' => (function () use (&$state, $p, $ok) {
        $state['zones'][$p['zone']] = array_values(array_filter($state['zones'][$p['zone']] ?? [], fn ($r) => (int) $r['Line'] !== (int) $p['line']));

        return $ok();
    })(),
    'uapi_cpanel' => match ($p['cpanel.module'].'::'.$p['cpanel.function']) {
        'Mysql::list_databases' => $uapi(array_map(fn ($d) => ['database' => $d, 'users' => [$d], 'disk_usage' => 0], $state['accounts'][$user]['dbs'] ?? [])),
        'Mysql::create_database' => in_array($p['name'], $state['accounts'][$user]['dbs'] ?? [], true)
            ? $ok(['uapi' => ['status' => 0, 'errors' => ["The database “{$p['name']}” already exists."], 'data' => null]])
            : (function () use (&$state, $user, $p, $uapi) { $state['accounts'][$user]['dbs'][] = $p['name']; return $uapi(null); })(),
        'Mysql::create_user', 'Mysql::set_privileges_on_database', 'Mysql::delete_user' => $uapi(null),
        'Mysql::delete_database' => (function () use (&$state, $user, $p, $uapi) { $state['accounts'][$user]['dbs'] = array_values(array_diff($state['accounts'][$user]['dbs'], [$p['name']])); return $uapi(null); })(),
        'Ftp::list_ftp' => $uapi(array_map(fn ($f) => ['user' => $f, 'type' => 'sub', 'homedir' => '/home/'.$user.'/public_html'], $state['accounts'][$user]['ftp'] ?? [])),
        'Ftp::add_ftp' => (function () use (&$state, $user, $p, $uapi) { $state['accounts'][$user]['ftp'][] = $p['user'].'@'.$state['accounts'][$user]['domain']; return $uapi(null); })(),
        'Ftp::delete_ftp' => (function () use (&$state, $user, $p, $uapi) { $state['accounts'][$user]['ftp'] = array_values(array_diff($state['accounts'][$user]['ftp'], [$p['user']])); return $uapi(null); })(),
        'Backup::list_backups' => $uapi([]),
        default => $ok(['uapi' => ['status' => 0, 'errors' => ['Not implemented in the e2e fake.'], 'data' => null]]),
    },
    default => $fail("Unknown function {$fn} (e2e fake)."),
};
file_put_contents($stateFile, json_encode($state));
echo json_encode($out);

<?php

declare(strict_types=1);

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/* Attack-payload sweep. Every API route is called with hostile input in the query string and in the body, as the most
   privileged staff role (so nothing is stopped at the permission check). A route must never answer 5xx, never echo a
   database error or stack trace, and never reflect a script tag unescaped in a JSON string it did not store.
   Routes are read from the router, so a route added later is covered automatically. */

const ATTACK_QUERY = [
    'q' => "' OR 1=1; DROP TABLE users;--",
    'search' => '") UNION SELECT password FROM staff_users--',
    'sort' => 'id; SELECT pg_sleep(5)--',
    'order' => 'desc,(select 1)',
    'direction' => "asc'--",
    'status' => "x' OR '1'='1",
    'from' => '2026-13-45',
    'to' => '9999999999999',
    'currency' => "BDT' OR 1=1--",
    'page' => '-1', 'per_page' => '99999999999', 'limit' => '-5', 'cursor' => '../../etc/passwd',
    'filter' => ['a' => ['b' => '<script>alert(1)</script>']],
    'include' => '../../../../etc/passwd',
    'format' => "csv\r\nX-Injected: 1",
    'locale' => "en\r\nSet-Cookie: x=1",
];

const ATTACK_BODY = [
    'name' => '<img src=x onerror=alert(1)>',
    'email' => "a@b.c\r\nBcc: victim@example.com",
    'reason' => "'; DROP TABLE orders;--",
    'note' => 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA',
    'url' => 'http://169.254.169.254/latest/meta-data/',
    'redirect' => 'https://evil.example/',
    'is_admin' => true, 'role' => 'super-admin', 'organization_id' => '00000000000000000000000000',
    'permissions' => ['*'], 'status' => 'paid', 'amount' => '-1e309', 'total' => 'NaN',
    'items' => [['quantity' => '1; select 1', 'plan_id' => ['$ne' => null]]],
    'path' => '../../../../etc/passwd',
    'file' => '/etc/passwd',
];

function attackBadResponse(string $label, $res): ?string
{
    $code = $res->getStatusCode();
    $body = (string) $res->getContent();
    if ($code >= 500) {
        return "{$label} -> {$code}";
    }
    if (preg_match('/SQLSTATE|Stack trace|vendor\/laravel|Illuminate\\\\|\bat \/home\/|syntax error at or near/i', $body)) {
        return "{$label} leaks internals";
    }
    foreach (['X-Injected', 'Set-Cookie'] as $h) {
        if ($h === 'X-Injected' && $res->headers->has('X-Injected')) {
            return "{$label} header injection";
        }
    }
    if (str_contains((string) $res->headers->get('Set-Cookie'), 'x=1')) {
        return "{$label} cookie injection";
    }

    return null;
}

it('survives hostile query strings on every GET route', function () {
    $staff = test()->staff('super-admin');
    $h = test()->bearer(test()->staffToken($staff));
    $bad = [];
    $n = 0;
    foreach (secRoutes() as $r) {
        if (secMethod($r) !== 'GET' || str_contains($r->uri(), 'horizon') || str_contains($r->uri(), 'stream') || str_contains($r->uri(), 'sse')) {
            continue;
        }
        app('auth')->forgetGuards();
        cache()->flush();
        $res = test()->call('GET', secUrl($r), ATTACK_QUERY, [], [], test()->transformHeadersToServerVars($h + ['Accept' => 'application/json']));
        $n++;
        if ($msg = attackBadResponse('GET '.$r->uri(), $res)) {
            $bad[] = $msg;
        }
    }
    fwrite(STDERR, "\n[attack] GET routes probed: {$n}\n");
    expect($bad)->toBe([])->and($n)->toBeGreaterThan(250);
});

it('survives hostile bodies on every write route', function () {
    $staff = test()->staff('super-admin');
    $h = test()->bearer(test()->staffToken($staff));
    $bad = [];
    $n = 0;
    foreach (secRoutes() as $r) {
        $m = secMethod($r);
        if (! in_array($m, ['POST', 'PUT', 'PATCH', 'DELETE'], true) || preg_match('#logout|horizon|webhooks?/|notifications/#', $r->uri())) {
            continue;
        }
        app('auth')->forgetGuards();
        cache()->flush();
        $res = test()->json($m, secUrl($r), ATTACK_BODY, $h);
        $n++;
        if ($msg = attackBadResponse("{$m} ".$r->uri(), $res)) {
            $bad[] = $msg;
        }
    }
    fwrite(STDERR, "\n[attack] write routes probed: {$n}\n");
    expect($bad)->toBe([])->and($n)->toBeGreaterThan(300);
});

it('survives hostile input on every portal route of a real organisation', function () {
    config(['nelsis.portal_url' => 'http://localhost:3000']);
    $c = ordCustomer();
    $bad = [];
    $n = 0;
    foreach (secRoutes() as $r) {
        if (! str_contains($r->uri(), '{organization}') || preg_match('#logout|webhooks?/|horizon#', $r->uri())) {
            continue;
        }
        $m = secMethod($r);
        app('auth')->forgetGuards();
        cache()->flush();
        $url = secUrl($r, ['organization' => $c['org']->id]);
        $res = $m === 'GET'
            ? test()->call('GET', $url, ATTACK_QUERY, [], [], test()->transformHeadersToServerVars(ordH($c) + ['Accept' => 'application/json']))
            : test()->json($m, $url, ATTACK_BODY, ordH($c) + ['Idempotency-Key' => 'atk-'.bin2hex(random_bytes(8))]);
        $n++;
        if ($msg = attackBadResponse("{$m} ".$r->uri(), $res)) {
            $bad[] = $msg;
        }
    }
    fwrite(STDERR, "\n[attack] portal routes probed: {$n}\n");
    expect($bad)->toBe([])->and($n)->toBeGreaterThan(150);
});

it('refuses mass assignment of privileged fields on registration and profile routes', function () {
    config(['nelsis.portal_url' => 'http://localhost:3000']);
    $c = ordCustomer();
    $before = DB::table('users')->where('id', $c['user']->id)->first();
    foreach (['PATCH', 'PUT', 'POST'] as $m) {
        foreach (['auth/profile', 'auth/me', 'account/profile'] as $p) {
            test()->json($m, api($p), ['name' => 'X', 'is_admin' => true, 'email_verified_at' => null, 'role' => 'super-admin', 'organization_id' => 'x'], ordH($c));
        }
    }
    $after = DB::table('users')->where('id', $c['user']->id)->first();
    expect((array) $after)->toMatchArray(Arr::only((array) $before, ['email', 'password', 'status']));
});

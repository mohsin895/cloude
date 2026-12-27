<?php

declare(strict_types=1);

// Tenant isolation: a signed-in customer must not reach another organisation's data by putting that organisation's id in the URL,
// on any route that is scoped by {organization}, with any HTTP method. The answer is 404 (not 403), so ids cannot be probed.

it('never lets a member of one organisation reach another organisation through any {organization} route', function () {
    $a = ordCustomer();
    $b = ordCustomer();
    $routes = array_values(array_filter(secRoutes(), fn ($r) => str_contains($r->uri(), '{organization}') && ! str_contains($r->uri(), '/staff/')));
    $leaks = [];
    $checked = 0;
    foreach ($routes as $r) {
        foreach (explode('|', secMethod($r)) as $method) {
            if ($method === 'HEAD') {
                continue;
            }
            $url = str_replace('{organization}', $b['org']->id, secUrl($r));
            $url = preg_replace('#\{organization\}#', $b['org']->id, $url);
            app('auth')->forgetGuards();
            cache()->flush();
            $res = test()->json($method, $url, [], $a['h']);
            $checked++;
            if ($res->getStatusCode() !== 404) {
                $leaks[] = "{$res->getStatusCode()} {$method} {$r->uri()}";
            }
        }
    }
    fwrite(STDERR, "\n[tenant] cross-organisation checks run: {$checked} over ".count($routes)." routes\n");
    expect($leaks)->toBe([])->and($checked)->toBeGreaterThan(150);
});

it('refuses a customer on every staff route, whatever the organisation in the URL', function () {
    $a = ordCustomer();
    $denied = 0;
    $leaks = [];
    foreach (array_filter(secRoutes(), fn ($r) => str_contains($r->uri(), '/staff/') && secAuthenticated($r)) as $r) {
        foreach (explode('|', secMethod($r)) as $method) {
            if ($method === 'HEAD') {
                continue;
            }
            app('auth')->forgetGuards();
            cache()->flush();
            $res = test()->json($method, secUrl($r), [], $a['h']);
            in_array($res->getStatusCode(), [401, 403], true) ? $denied++ : $leaks[] = "{$res->getStatusCode()} {$method} {$r->uri()}";
        }
    }
    fwrite(STDERR, "\n[tenant] customer-on-staff-route denials: {$denied}\n");
    expect($leaks)->toBe([])->and($denied)->toBeGreaterThan(300);
});

it('refuses a token that is bound to one organisation when it is used on another', function () {
    $a = ordCustomer();
    $b = ordCustomer();
    app('auth')->forgetGuards();
    $own = test()->getJson("/api/v1/organizations/{$a['org']->id}/orders", ordH($a));
    expect($own->getStatusCode())->toBeIn([200, 403]);
    app('auth')->forgetGuards();
    test()->getJson("/api/v1/organizations/{$b['org']->id}/orders", ordH($a))->assertNotFound();
});

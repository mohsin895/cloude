<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

/* Phase 18 · public attack surface. Every route that exists is classified from the live route table. */

/** Routes that are intentionally reachable without a session. Anything else without authentication fails the test. */
const SEC_PUBLIC = [
    '#^api/v1/public/#', '#^api/v1/auth/#', '#^api/v1/staff/auth/(login|login/mfa|password/forgot|password/reset)$#', '#^api/v1/cart#', '#^api/v1/support/#',
    '#^api/v1/(oauth/token|oauth/revoke)$#', '#^api/v1/webhooks/#', '#^api/v1/hosting/webhooks/#', '#^api/v1/integrations/inbound/#', '#^api/v1/payments/(notifications|return|sandbox)/#',
    '#^api/v1/invitations/preview$#', '#^api/v1/agent/report$#', '#^api/v1/compute/plans/\{plan\}/options$#', '#^api/v1/health$#',
];

it('exposes only allow-listed routes without authentication', function () {
    $open = array_filter(secRoutes(), fn ($r) => ! secAuthenticated($r));
    $unexpected = [];
    foreach ($open as $r) {
        $listed = false;
        foreach (SEC_PUBLIC as $p) {
            $listed = $listed || preg_match($p, $r->uri()) === 1;
        }
        if (! $listed) {
            $unexpected[] = secMethod($r).' '.$r->uri();
        }
    }
    expect($unexpected)->toBe([]);
    expect(count($open))->toBeGreaterThan(50);
});

it('answers every authenticated API route with 401 when no credentials are sent', function () {
    $bad = [];
    $n = 0;
    foreach (array_filter(secRoutes(), fn ($r) => secAuthenticated($r)) as $r) {
        app('auth')->forgetGuards();
        $res = test()->call(secMethod($r), secUrl($r), [], [], [], ['HTTP_ACCEPT' => 'application/json']);
        $n++;
        if ($res->getStatusCode() !== 401) {
            $bad[] = secMethod($r).' '.$r->uri().' → '.$res->getStatusCode();
        }
    }
    expect($bad)->toBe([])->and($n)->toBeGreaterThan(600);
});

it('puts a rate limiter on every API route', function () {
    $without = [];
    foreach (secRoutes() as $r) {
        if (! secThrottled($r) && ! in_array($r->uri(), ['api/v1/health'], true)) {
            $without[] = secMethod($r).' '.$r->uri();
        }
    }
    expect($without)->toBe([]);
});

it('limits every sign-in style endpoint with the strict auth limiter', function () {
    $weak = [];
    foreach (secRoutes() as $r) {
        if (preg_match('#^api/v1/(staff/)?auth/(login|login/mfa|register|password/forgot|password/reset|email/verify|sso/discover|social/\{provider\}/(start|callback))$|^api/v1/invitations/preview$#', $r->uri()) && ! in_array('auth', secThrottleNames($r), true)) {
            $weak[] = $r->uri();
        }
    }
    expect($weak)->toBe([]);
});

it('does not register Laravel’s local file route, which would allow PUT uploads', function () {
    expect(Route::has('storage.local'))->toBeFalse();
    foreach (Route::getRoutes()->getRoutes() as $r) {
        expect($r->uri())->not->toStartWith('storage/');
    }
});

it('keeps the API documentation closed outside a local environment', function () {
    test()->getJson('/docs/api')->assertForbidden();
    test()->getJson('/docs/api.json')->assertForbidden();
});

it('never reveals a stack trace or file path in an error', function () {
    app('auth')->forgetGuards();
    $res = test()->getJson('/api/v1/public/products/'.str_repeat('a', 5000));
    expect($res->getContent())->not->toContain('/home/')->not->toContain('vendor/laravel')->not->toContain('Stack trace')->not->toContain('SQLSTATE');
    $res = test()->postJson('/api/v1/auth/login', ['email' => ['x'], 'password' => str_repeat('p', 100000)]);
    expect($res->getContent())->not->toContain('vendor/laravel')->not->toContain('SQLSTATE');
});

it('rejects unknown methods and malformed JSON cleanly', function () {
    test()->call('TRACE', '/api/v1/public/site')->assertStatus(405);
    test()->call('POST', '/api/v1/auth/login', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], '{"email":')->assertStatus(422);
});

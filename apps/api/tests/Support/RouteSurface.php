<?php

declare(strict_types=1);

use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;

/** Helpers that read the live route table, so security tests cover every route that exists, including ones added later. */
const SEC_ID = '01hzzzzzzzzzzzzzzzzzzzzzzz';

/** @return list<LaravelRoute> */
function secRoutes(): array
{
    return array_values(array_filter(Route::getRoutes()->getRoutes(), fn (LaravelRoute $r) => str_starts_with($r->uri(), 'api/')));
}

/** @return list<string> */
function secMiddleware(LaravelRoute $r): array
{
    return array_map('strval', app('router')->resolveMiddleware($r->gatherMiddleware(), $r->excludedMiddleware()));
}

function secAuthenticated(LaravelRoute $r): bool
{
    foreach (secMiddleware($r) as $m) {
        if (str_starts_with($m, 'auth:') || str_contains($m, 'Authenticate')) {
            return true;
        }
    }

    return false;
}

/** @return list<string> permissions required through `permission:` middleware */
function secPermissions(LaravelRoute $r): array
{
    $out = [];
    foreach (secMiddleware($r) as $m) {
        if (str_contains($m, 'RequirePermission:')) {
            $out[] = substr($m, strpos($m, 'RequirePermission:') + 18);
        } elseif (str_starts_with($m, 'permission:')) {
            $out[] = substr($m, 11);
        }
    }

    return $out;
}

function secThrottled(LaravelRoute $r): bool
{
    foreach (secMiddleware($r) as $m) {
        if (str_contains($m, 'throttle') || str_contains($m, 'Throttle')) {
            return true;
        }
    }

    return false;
}

/** A value that satisfies the route's own `where` constraint, so the request reaches the middleware instead of a 404. */
function secValue(LaravelRoute $r, string $name): string
{
    $pattern = $r->wheres[$name] ?? null;
    if ($pattern === null) {
        return SEC_ID;
    }
    $candidates = [SEC_ID, 'a', 'abc', '1', '1.a', 'a.b', explode('|', trim($pattern, '()'))[0]];
    foreach ($candidates as $c) {
        if (preg_match('#^(?:'.$pattern.')$#u', $c) === 1) {
            return $c;
        }
    }

    return SEC_ID;
}

function secUrl(LaravelRoute $r, array $params = []): string
{
    $uri = preg_replace_callback('/\{(\w+)\??\}/', fn ($m) => $params[$m[1]] ?? secValue($r, $m[1]), $r->uri());

    return '/'.$uri;
}

function secMethod(LaravelRoute $r): string
{
    return collect($r->methods())->first(fn ($m) => $m !== 'HEAD');
}

/** @return list<string> every limiter on the route (the api group's own plus any route-level one) */
function secThrottleNames(LaravelRoute $r): array
{
    $out = [];
    foreach (secMiddleware($r) as $m) {
        if (str_contains($m, 'ThrottleRequests:')) {
            $out[] = substr($m, strpos($m, 'ThrottleRequests:') + 17);
        }
    }

    return $out;
}

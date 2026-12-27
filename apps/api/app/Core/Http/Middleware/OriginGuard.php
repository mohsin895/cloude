<?php

declare(strict_types=1);

namespace App\Core\Http\Middleware;

use App\Core\Exceptions\ApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Locks the origin to the WAF / DDoS edge. Off until ORIGIN_AUTH_SECRET is set, so it is safe to ship in every environment.
 * With it on, a request that bypasses the edge (someone who learned the origin address) is refused before any application code runs.
 * Health probes stay open so load balancers and orchestrators can still reach them.
 */
final class OriginGuard
{
    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('nelsis.security.origin_secret', '');
        if ($secret === '' || in_array($request->path(), ['up', 'api/v1/health'], true)) {
            return $next($request);
        }
        if (! hash_equals($secret, (string) $request->header('X-Origin-Auth'))) {
            throw ApiException::make('security.origin_forbidden', 'Not available.', 403);
        }
        $header = (string) config('nelsis.security.client_ip_header', '');
        if ($header !== '') {
            $ip = trim((string) $request->header($header));
            if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                $request->server->set('REMOTE_ADDR', $ip); // trusted only because the edge proved itself above
            }
        }

        return $next($request);
    }
}

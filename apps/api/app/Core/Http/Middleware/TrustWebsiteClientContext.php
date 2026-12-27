<?php

declare(strict_types=1);

namespace App\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The Next.js server calls this API on behalf of browsers (backend-for-frontend). When — and only when —
 * the request carries the valid X-Site-Key, the visitor's IP and user agent forwarded in X-Client-IP and
 * X-Client-User-Agent are adopted, so rate limits, lockouts, login history and device labels describe
 * the real visitor instead of the website server. Without the key these headers are ignored.
 */
final class TrustWebsiteClientContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('nelsis.api.site_key');
        $given = (string) $request->headers->get('X-Site-Key', '');

        if ($expected !== '' && $given !== '' && hash_equals($expected, $given)) {
            $request->attributes->set('via_website', true);

            $ip = (string) $request->headers->get('X-Client-IP', '');
            if (filter_var($ip, FILTER_VALIDATE_IP)) {
                $request->server->set('REMOTE_ADDR', $ip);
                $request->headers->remove('X-Forwarded-For');
            }
            $ua = (string) $request->headers->get('X-Client-User-Agent', '');
            if ($ua !== '') {
                $request->headers->set('User-Agent', mb_substr($ua, 0, 500));
            }
        }

        return $next($request);
    }
}

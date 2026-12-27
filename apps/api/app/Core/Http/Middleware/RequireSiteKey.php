<?php

declare(strict_types=1);

namespace App\Core\Http\Middleware;

use App\Core\Exceptions\ApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Public write endpoints (contact form) are called server-side by the Next.js site with X-Site-Key.
 * This identifies the caller; it is not a user credential and is never shipped to browsers.
 */
final class RequireSiteKey
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('nelsis.api.site_key');
        $given = (string) $request->headers->get('X-Site-Key', '');

        if ($expected === '' || ! hash_equals($expected, $given)) {
            throw ApiException::make('auth.site_key_invalid', 'A valid X-Site-Key header is required.', 401);
        }

        return $next($request);
    }
}

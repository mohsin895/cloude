<?php

declare(strict_types=1);

namespace App\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets browsers, the CDN and the website's data cache reuse anonymous, read-only public responses.
 * Only GET requests with no credentials, answered 200, on the allow-listed paths in config('nelsis.cache.public').
 * Adds a strong ETag and answers If-None-Match with 304, so revalidation costs no body.
 */
final class PublicCache
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if (! $request->isMethod('GET') || $response->getStatusCode() !== 200 || $request->hasHeader('Authorization') || $request->cookies->count() > 0) {
            return $response;
        }
        $ttl = $this->ttl($request->path());
        if ($ttl === null || $response->headers->has('Set-Cookie')) {
            return $response;
        }
        $etag = '"'.sha1((string) $response->getContent()).'"';
        $response->headers->set('Cache-Control', sprintf('public, max-age=%d, s-maxage=%d, stale-while-revalidate=%d', min($ttl, 60), $ttl, $ttl * 2));
        $response->headers->set('ETag', $etag);
        $response->headers->set('Vary', 'Accept-Encoding, X-Timezone');
        if (trim((string) $request->header('If-None-Match')) === $etag) {
            $response->setNotModified();
        }

        return $response;
    }

    private function ttl(string $path): ?int
    {
        foreach ((array) config('nelsis.cache.public', []) as $pattern => $ttl) {
            if (preg_match('#^api/v1/public/'.$pattern.'$#', $path) === 1) {
                return (int) $ttl;
            }
        }

        return null;
    }
}

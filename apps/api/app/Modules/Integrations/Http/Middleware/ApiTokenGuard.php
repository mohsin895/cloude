<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Http\Middleware;

use App\Core\Exceptions\ApiException;
use App\Modules\Identity\Models\AccessToken;
use App\Modules\Integrations\Models\ApiRequestLog;
use App\Modules\Management\Services\SettingsRegistry;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Applies to every request made with an organisation API key or an OAuth access token (browser sessions pass straight through).
 * It enforces, in order: sandbox keys only on sandbox routes and live keys only on live routes, the key's IP allow-list, and
 * its per-minute rate limit (with standard headers). After the response it records one log row: route template, status,
 * duration and caller address, never bodies, query strings, headers or tokens.
 */
final class ApiTokenGuard
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $this->token($request);
        if ($token === null) {
            return $next($request);
        }
        $request->attributes->set('api_token_id', $token->id);
        $request->attributes->set('api_started', microtime(true));
        $onSandbox = str_starts_with($request->path(), 'api/v1/sandbox/');
        if ($token->environment === 'sandbox' && ! $onSandbox) {
            throw ApiException::make('api.sandbox_key_on_live', 'This is a sandbox key. Use it only on the sandbox API (/api/v1/sandbox/…).', 403);
        }
        if ($token->environment === 'live' && $onSandbox) {
            throw ApiException::make('api.live_key_on_sandbox', 'This is a live key. The sandbox needs a sandbox key.', 403);
        }
        if ($token->environment === 'sandbox' && ! SettingsRegistry::get('integrations', 'sandbox_enabled')) {
            throw ApiException::make('api.sandbox_disabled', 'The developer sandbox is switched off.', 403);
        }
        if (! empty($token->ip_allowlist) && ! self::ipAllowed((string) $request->ip(), (array) $token->ip_allowlist)) {
            throw ApiException::make('api.ip_not_allowed', 'This key cannot be used from your IP address.', 403);
        }

        $limit = max(1, (int) ($token->rate_limit_per_minute ?: SettingsRegistry::int('integrations', 'api_default_rate_limit')));
        $key = 'api-key:'.$token->id;
        if (RateLimiter::tooManyAttempts($key, $limit)) {
            $retry = RateLimiter::availableIn($key);
            $request->attributes->set('api_error', 'api.rate_limited');

            return response()->json(['type' => 'about:blank', 'title' => 'Too Many Requests', 'status' => 429, 'code' => 'api.rate_limited', 'detail' => "Rate limit of {$limit} requests per minute exceeded. Retry in {$retry} seconds."], 429, $this->headers($limit, 0, $retry) + ['Retry-After' => (string) $retry]);
        }
        RateLimiter::hit($key, 60);
        $response = $next($request);
        foreach ($this->headers($limit, RateLimiter::remaining($key, $limit), RateLimiter::availableIn($key)) as $h => $v) {
            $response->headers->set($h, $v);
        }
        $token->forceFill(['last_ip' => $request->ip()])->saveQuietly();

        return $response;
    }

    public function terminate(Request $request, Response $response): void
    {
        $id = $request->attributes->get('api_token_id');
        if ($id === null) {
            return;
        }
        try {
            $token = AccessToken::query()->find($id);
            $route = $request->route();
            $code = null;
            if ($response->getStatusCode() >= 400 && str_contains((string) $response->headers->get('Content-Type'), 'json')) {
                $code = mb_substr((string) (json_decode((string) $response->getContent(), true)['code'] ?? ''), 0, 60) ?: null;
            }
            ApiRequestLog::query()->create([
                'token_id' => $id, 'organization_id' => $token?->organization_id, 'kind' => $token?->kind === 'oauth' ? 'oauth' : 'api', 'environment' => $token !== null ? $token->environment : 'live',
                'method' => $request->method(), 'route' => mb_substr(preg_replace('#^api/v1/#', '/', $route?->uri() ?? 'unmatched') ?? '', 0, 160), 'status' => $response->getStatusCode(),
                'duration_ms' => (int) round((microtime(true) - (float) $request->attributes->get('api_started', microtime(true))) * 1000), 'ip' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 160) ?: null, 'error_code' => $code ?? $request->attributes->get('api_error'), 'created_at' => now(),
            ]);
        } catch (\Throwable) {
            // A logging problem must never turn a good response into an error.
        }
    }

    private function token(Request $request): ?AccessToken
    {
        $bearer = $request->bearerToken();
        if ($bearer === null || $bearer === '') {
            return null;
        }
        $user = $request->user('sanctum');
        $t = $user?->currentAccessToken();

        return $t instanceof AccessToken && in_array($t->kind, ['api', 'oauth'], true) ? $t : null;
    }

    /** @return array<string, string> */
    private function headers(int $limit, int $remaining, int $reset): array
    {
        return ['X-RateLimit-Limit' => (string) $limit, 'X-RateLimit-Remaining' => (string) max(0, $remaining), 'X-RateLimit-Reset' => (string) (time() + $reset)];
    }

    /** @param  list<string>  $allowed  addresses or CIDR ranges */
    public static function ipAllowed(string $ip, array $allowed): bool
    {
        foreach ($allowed as $rule) {
            if (! str_contains((string) $rule, '/')) {
                if ($ip === $rule) {
                    return true;
                }

                continue;
            }
            [$net, $bits] = explode('/', (string) $rule);
            $a = @inet_pton($ip);
            $b = @inet_pton($net);
            if ($a === false || $b === false || strlen($a) !== strlen($b)) {
                continue;
            }
            $bits = (int) $bits;
            $bytes = intdiv($bits, 8);
            if (strncmp($a, $b, $bytes) !== 0) {
                continue;
            }
            $rem = $bits % 8;
            if ($rem === 0 || ((ord($a[$bytes]) ^ ord($b[$bytes])) >> (8 - $rem)) === 0) {
                return true;
            }
        }

        return false;
    }
}

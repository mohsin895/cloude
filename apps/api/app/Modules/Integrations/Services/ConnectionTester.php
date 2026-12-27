<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Services;

use App\Core\Exceptions\ApiException;
use App\Modules\Integrations\Models\IntegrationConnection;
use App\Modules\Integrations\Models\IntegrationHealthCheck;
use App\Modules\Integrations\Models\IntegrationProvider;
use App\Modules\Management\Services\SettingsRegistry;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * Calls a provider's health endpoint with the connection's stored credentials and records what happened. A test is "ok" only when
 * the provider answered with the expected status; it never reads or stores the response body, so a provider reply cannot leak
 * into the logs. Capabilities are marked detected only when their own probe succeeds on this account.
 */
final class ConnectionTester
{
    public function __construct(private readonly IntegrationLogger $logger, private readonly AlertService $alerts) {}

    /** @return array{ok:bool, status:?int, ms:int, message:string, capabilities:?array<string,bool>} */
    public function run(IntegrationConnection $c, bool $detectCapabilities = false, string $source = 'manual'): array
    {
        $c->loadMissing('provider');
        $p = $c->provider;
        $health = $p->health;
        if (($p->linked['module'] ?? null) === null && $health !== null && $p->base_url === null && $c->base_url === null) {
            return $this->finish($c, ['ok' => false, 'status' => null, 'ms' => 0, 'message' => 'Set the base URL for your account before testing.', 'capabilities' => null], $source);
        }
        if ($health === null || ($p->linked['module'] ?? null) !== null) {
            return $this->finish($c, ['ok' => false, 'status' => null, 'ms' => 0, 'message' => 'This provider has no health check defined, so it cannot be tested from here.', 'capabilities' => null], $source, untestable: true);
        }
        $missing = collect($p->auth['fields'] ?? [])->filter(fn ($f) => ($f['required'] ?? true) && trim((string) ($c->credentials[$f['key']] ?? '')) === '')->pluck('label')->all();
        if ($missing !== []) {
            return $this->finish($c, ['ok' => false, 'status' => null, 'ms' => 0, 'message' => 'Missing credentials: '.implode(', ', $missing).'.', 'capabilities' => null], $source);
        }

        $r = $this->call($c, (string) $health['method'], (string) $health['path']);
        $caps = null;
        if ($r['ok'] && $detectCapabilities && ! empty($p->probes)) {
            $caps = [];
            foreach ($p->probes as $name => $probe) {
                $caps[$name] = $this->call($c, (string) $probe['method'], (string) $probe['path'])['ok'];
            }
        }

        return $this->finish($c, $r + ['capabilities' => $caps], $source);
    }

    /** @return array{ok:bool, status:?int, ms:int, message:string} */
    private function call(IntegrationConnection $c, string $method, string $path): array
    {
        $p = $c->provider;
        $creds = $c->credentials ?? [];
        $secrets = SecretRedactor::valuesOf($creds);
        $base = $this->resolve((string) ($c->base_url ?: $p->base_url), $creds, $c->api_version ?: $p->default_version);
        $url = rtrim($base, '/').$this->resolve($path, $creds, null, urlEncode: true);
        $started = microtime(true);
        try {
            $target = UrlGuard::check($url);
            $req = $this->request($p, $creds)->timeout(10)->connectTimeout(5)->withoutRedirecting()->acceptJson()
                ->withOptions(['curl' => [CURLOPT_RESOLVE => ["{$target['host']}:{$target['port']}:{$target['ip']}"]]]);
            $query = $this->queryAuth($p, $creds);
            $res = strtoupper($method) === 'GET' ? $req->get($this->withQuery($url, $query)) : $req->send(strtoupper($method), $this->withQuery($url, $query));
            $ms = (int) round((microtime(true) - $started) * 1000);
            $status = $res->status();
            $ok = $status >= 200 && $status < 300;

            return ['ok' => $ok, 'status' => $status, 'ms' => $ms, 'message' => $ok ? "Reachable and authorised (HTTP {$status})." : $this->explain($status)];
        } catch (ApiException $e) {
            return ['ok' => false, 'status' => null, 'ms' => 0, 'message' => $e->getMessage()];
        } catch (\Throwable $e) {
            $ms = (int) round((microtime(true) - $started) * 1000);

            return ['ok' => false, 'status' => null, 'ms' => $ms, 'message' => 'Could not reach the provider: '.mb_substr(SecretRedactor::text($e->getMessage(), $secrets), 0, 160)];
        }
    }

    /** @param  array<string, mixed>  $creds */
    private function request(IntegrationProvider $p, array $creds): PendingRequest
    {
        $a = $p->auth;
        $req = Http::withHeaders(['User-Agent' => 'Nelsis-Integrations/1.0']);
        $style = $a['style'] ?? 'none';
        $secret = (string) ($creds[$a['secret_field'] ?? ''] ?? '');
        $req = match ($style) {
            'bearer' => $req->withToken($secret),
            'header' => $req->withHeaders([(string) $a['header'] => ((string) ($a['prefix'] ?? '')).$secret]),
            'basic' => $req->withBasicAuth((string) ($a['user'] ?? ($creds[$a['user_field'] ?? ''] ?? '')), (string) ($creds[$a['pass_field'] ?? ''] ?? '')),
            default => $req,
        };
        if (str_contains((string) $p->base_url, '{version}') === false && isset($a['extra_headers'])) {
            $req = $req->withHeaders((array) $a['extra_headers']);
        }

        return $req;
    }

    /**
     * @param  array<string, mixed>  $creds
     * @return array<string, string>
     */
    private function queryAuth(IntegrationProvider $p, array $creds): array
    {
        $out = [];
        foreach ((array) ($p->auth['query'] ?? []) as $param => $field) {
            $out[$param] = (string) ($creds[$field] ?? '');
        }

        return $out;
    }

    /** @param  array<string, string>  $query */
    private function withQuery(string $url, array $query): string
    {
        return $query === [] ? $url : $url.(str_contains($url, '?') ? '&' : '?').http_build_query($query);
    }

    /** @param  array<string, mixed>  $creds */
    private function resolve(string $template, array $creds, ?string $version, bool $urlEncode = false): string
    {
        $template = str_replace('{version}', (string) $version, $template);

        return (string) preg_replace_callback('/\{([a-z_]+)\}/', fn ($m) => isset($creds[$m[1]]) ? ($urlEncode ? rawurlencode((string) $creds[$m[1]]) : (string) $creds[$m[1]]) : $m[0], $template);
    }

    private function explain(int $status): string
    {
        return match (true) {
            $status === 401 => 'The provider rejected the credentials (HTTP 401).',
            $status === 403 => 'The credentials are valid but lack permission for this check (HTTP 403).',
            $status === 404 => 'The check address was not found (HTTP 404). Verify the base URL and API version.',
            $status === 429 => 'The provider is rate limiting this account (HTTP 429).',
            $status >= 500 => "The provider reported a server error (HTTP {$status}).",
            default => "Unexpected answer (HTTP {$status}).",
        };
    }

    /**
     * @param  array{ok:bool, status:?int, ms:int, message:string, capabilities:?array<string,bool>}  $r
     * @return array{ok:bool, status:?int, ms:int, message:string, capabilities:?array<string,bool>}
     */
    private function finish(IntegrationConnection $c, array $r, string $source, bool $untestable = false): array
    {
        $threshold = SettingsRegistry::int('integrations', 'failure_threshold');
        $failures = $r['ok'] ? 0 : $c->consecutive_failures + 1;
        $status = $untestable ? 'untested' : ($r['ok'] ? 'healthy' : ($failures >= $threshold ? 'down' : 'degraded'));
        $c->forceFill([
            'last_tested_at' => now(), 'last_test_ok' => $untestable ? null : $r['ok'], 'last_test_message' => mb_substr($r['message'], 0, 300), 'last_test_ms' => $r['ms'] ?: null,
            'consecutive_failures' => $untestable ? $c->consecutive_failures : $failures, 'status' => $status,
            'capabilities_detected' => $r['capabilities'] ?? $c->capabilities_detected,
        ])->save();
        if (! $untestable) {
            IntegrationHealthCheck::query()->create(['connection_id' => $c->id, 'ok' => $r['ok'], 'status_code' => $r['status'], 'latency_ms' => $r['ms'] ?: null, 'message' => mb_substr($r['message'], 0, 300), 'checked_at' => now()]);
            $this->alerts->evaluate($c);
        }
        $this->logger->write($c, 'outbound', $source === 'manual' ? 'connection.test' : 'health.check', $untestable ? 'warning' : ($r['ok'] ? 'info' : 'error'), $r['message'], ['source' => $source, 'environment' => $c->environment], $r['status'], $r['ms'] ?: null);

        return $r;
    }
}

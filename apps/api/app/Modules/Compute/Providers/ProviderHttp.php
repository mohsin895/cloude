<?php

declare(strict_types=1);

namespace App\Modules\Compute\Providers;

use App\Modules\Hosting\Panels\PanelHttp;
use App\Modules\Providers\Models\ProviderAccount;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * HTTPS to one provider account: our request budget first, fixed timeouts, TLS verification, no
 * redirects, and one redacted row in compute_operation_logs per attempt. Failures are classified for
 * the retry queue: network errors, timeouts, 408, 5xx and rate limits are transient; 401/403 are a
 * credentials problem; other 4xx are returned so the adapter can read the provider's own message.
 */
final class ProviderHttp
{
    /** The operation and attempt the next calls belong to (set by the runner). */
    public static ?string $operationId = null;

    public static int $attempt = 0;

    /** Set while fetching a short-lived console session: its response is never stored. */
    public static bool $quiet = false;

    /** @param (callable(Response): ?int)|null $rateLimitedBody returns seconds to wait when a 4xx body says "rate limited" (Hetzner Robot answers 403) */
    public function __construct(private readonly ProviderAccount $account, private readonly string $defaultEndpoint, private readonly mixed $rateLimitedBody = null) {}

    public function baseUrl(): string
    {
        $endpoint = trim((string) ($this->account->endpoint ?: $this->defaultEndpoint));
        if (! preg_match('#^https?://#i', $endpoint)) {
            $endpoint = 'https://'.$endpoint;
        }
        $parts = parse_url($endpoint) ?: [];
        $scheme = ($parts['scheme'] ?? 'https') === 'http' && config('nelsis.compute.scheme') === 'http' && ! app()->isProduction() ? 'http' : 'https';
        $host = (string) ($parts['host'] ?? '');
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';
        $path = rtrim((string) ($parts['path'] ?? ''), '/');

        return $scheme.'://'.$host.$port.$path;
    }

    /** Refuse endpoints that resolve to private, loopback or reserved addresses (SSRF) unless allowed for development. */
    public static function assertSafeEndpoint(string $endpoint): void
    {
        if ((bool) config('nelsis.compute.allow_private_hosts')) {
            return;
        }
        $host = (string) (parse_url(preg_match('#^https?://#i', $endpoint) ? $endpoint : 'https://'.$endpoint, PHP_URL_HOST) ?: '');
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : ($host !== '' ? (gethostbynamel($host) ?: []) : []);
        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $r) {
            $ips[] = $r['ipv6'] ?? null;
        }
        $ips = array_filter($ips);
        if ($ips === []) {
            throw ComputeException::config("{$host} does not resolve.");
        }
        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw ComputeException::config('Provider endpoints must be on a public address.');
            }
        }
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>|list<mixed>|null  $json
     * @param  array<string, mixed>|null  $form
     * @param  array<string, string>  $headers
     * @param  array{0: string, 1: string}|null  $basic
     * @param  list<int>  $tolerate  statuses the caller handles itself (Proxmox answers 500 for a missing VM)
     */
    public function request(string $method, string $path, array $query = [], ?array $json = null, ?array $form = null, array $headers = [], ?array $basic = null, array $tolerate = []): Response
    {
        self::assertSafeEndpoint($this->baseUrl());
        ProviderRateLimiter::acquire($this->account);
        $verify = $this->account->verify_tls || ! (bool) config('nelsis.compute.allow_insecure_tls');
        $req = Http::withHeaders($headers + ['Accept' => 'application/json', 'User-Agent' => 'NelsisCloud/1.0 (+compute)'])
            ->baseUrl($this->baseUrl())->timeout((int) config('nelsis.compute.timeout', 60))->connectTimeout(10)
            ->withOptions(['verify' => $verify, 'allow_redirects' => false]);
        if ($basic) {
            $req = $req->withBasicAuth($basic[0], $basic[1]);
        }
        $url = $path.($query ? '?'.http_build_query($query) : '');
        $started = hrtime(true);
        try {
            $response = match (true) {
                $form !== null => $req->asForm()->send($method, $url, ['form_params' => $form]),
                $json !== null => $req->asJson()->send($method, $url, ['json' => $json]),
                default => $req->send($method, $url),
            };
        } catch (ConnectionException $e) {
            $this->log($method, $path, $query, $form ?? $json, null, null, $started, null, 'Connection failed: '.Str::limit(PanelHttp::redactText($e->getMessage()), 200, ''));
            throw ComputeException::transient('Could not reach '.$this->account->label.': '.Str::limit((string) preg_replace('/\s+/', ' ', PanelHttp::redactText($e->getMessage())), 160, ''));
        }
        $remaining = $response->header('RateLimit-Remaining');
        $this->log($method, $path, $query, $form ?? $json, $response->status(), $response->body(), $started, $remaining !== '' ? (int) $remaining : null, null);
        $this->learnLimits($response);

        $status = $response->status();
        if ($this->rateLimitedBody && $status >= 400 && $status < 500 && ($wait = ($this->rateLimitedBody)($response)) !== null) {
            ProviderRateLimiter::backOff($this->account, $wait);
            throw ComputeException::rateLimited($wait, $this->account->label);
        }
        if (in_array($status, $tolerate, true)) {
            return $response;
        }
        if ($status === 401 || $status === 403) {
            throw ComputeException::config("{$this->account->label} refused the credentials (HTTP {$status}). Check the API token and its permissions.", $status);
        }
        if ($status === 408 || $status >= 500) {
            throw ComputeException::transient("{$this->account->label} returned HTTP {$status}.", $status);
        }
        if ($status >= 300 && $status < 400) {
            throw ComputeException::config("{$this->account->label} answered with a redirect (HTTP {$status}). Check the endpoint address.", $status);
        }

        return $response;
    }

    private function learnLimits(Response $r): void
    {
        if ($r->status() === 429) {
            $wait = (int) ($r->header('Retry-After') ?: 0);
            $reset = (int) ($r->header('RateLimit-Reset') ?: 0);
            $wait = $wait > 0 ? $wait : ($reset > time() ? $reset - time() : 60);
            ProviderRateLimiter::backOff($this->account, min($wait, 3600));
            throw ComputeException::rateLimited(min($wait, 3600), $this->account->label);
        }
        $remaining = $r->header('RateLimit-Remaining');
        $reset = (int) ($r->header('RateLimit-Reset') ?: 0);
        if ($remaining !== '' && (int) $remaining <= 1 && $reset > time()) {
            ProviderRateLimiter::backOff($this->account, min($reset - time(), 3600)); // stop before the provider has to refuse us
        }
    }

    /** @param array<array-key, mixed>|null $body @param array<string, mixed> $query */
    private function log(string $method, string $path, array $query, ?array $body, ?int $status, ?string $responseBody, int|float $started, ?int $remaining, ?string $error): void
    {
        DB::table('compute_operation_logs')->insert([
            'id' => strtolower((string) Str::ulid()), 'compute_operation_id' => self::$operationId, 'provider_account_id' => $this->account->id, 'attempt' => self::$attempt,
            'method' => $method, 'url' => Str::limit($path.($query ? '?'.http_build_query(PanelHttp::redact($query)) : ''), 490, ''), 'status_code' => $status,
            'duration_ms' => (int) round((hrtime(true) - $started) / 1e6), 'rate_limit_remaining' => $remaining,
            'request_excerpt' => $body ? Str::limit((string) json_encode(PanelHttp::redact($body), JSON_UNESCAPED_SLASHES), 2000, '') : null,
            'response_excerpt' => self::$quiet ? '[omitted]' : ($responseBody !== null ? Str::limit(PanelHttp::redactText($responseBody), 2000, '') : null), 'error' => $error, 'created_at' => now(),
        ]);
    }
}

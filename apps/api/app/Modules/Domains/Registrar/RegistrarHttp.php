<?php

declare(strict_types=1);

namespace App\Modules\Domains\Registrar;

use App\Modules\Compute\Providers\ComputeException;
use App\Modules\Compute\Providers\ProviderHttp;
use App\Modules\Compute\Providers\ProviderRateLimiter;
use App\Modules\Hosting\Panels\PanelHttp;
use App\Modules\Providers\Models\ProviderAccount;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * HTTPS to one registrar account with our own request budget first, fixed timeouts, TLS verification, no
 * redirects and one redacted row in domain_operation_logs per call. Bearer token auth. Credentials never leave here.
 */
final class RegistrarHttp
{
    public static ?string $operationId = null;

    public static int $attempt = 0;

    public function __construct(private readonly ProviderAccount $account, private readonly string $defaultEndpoint, private readonly string $label = 'The registrar') {}

    public function base(): string
    {
        $endpoint = trim((string) ($this->account->endpoint ?: $this->defaultEndpoint));
        if (! preg_match('#^https?://#i', $endpoint)) {
            $endpoint = 'https://'.$endpoint;
        }
        $p = parse_url($endpoint) ?: [];
        $scheme = ($p['scheme'] ?? 'https') === 'http' && config('nelsis.compute.scheme') === 'http' && ! app()->isProduction() ? 'http' : 'https';

        return $scheme.'://'.($p['host'] ?? '').(isset($p['port']) ? ':'.$p['port'] : '').rtrim((string) ($p['path'] ?? ''), '/');
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<array-key, mixed>|null  $json
     * @param  list<int>  $tolerate  statuses the adapter handles itself (404 for "no such domain")
     * @param  bool  $mutating  a POST/PUT/DELETE whose outcome is unknown if the connection dies after it was sent
     */
    public function request(string $method, string $path, array $query = [], ?array $json = null, string $token = '', array $tolerate = [], bool $mutating = false): Response
    {
        ProviderHttp::assertSafeEndpoint($this->base());
        try {
            ProviderRateLimiter::acquire($this->account);
        } catch (ComputeException $e) {
            throw RegistrarException::rateLimited(max(1, (int) ($e->retryAfter ?? 30)), $this->label);
        }
        $verify = $this->account->verify_tls || ! (bool) config('nelsis.compute.allow_insecure_tls');
        $req = Http::withToken($token)->withHeaders(['Accept' => 'application/json', 'User-Agent' => 'NelsisCloud/1.0 (+domains)'])
            ->baseUrl($this->base())->timeout((int) config('nelsis.domains.timeout', 45))->connectTimeout(10)
            ->withOptions(['verify' => $verify, 'allow_redirects' => false]);
        $url = $path.($query ? '?'.http_build_query($query) : '');
        $started = hrtime(true);
        try {
            $response = $json !== null ? $req->asJson()->send($method, $url, ['json' => $json]) : $req->send($method, $url);
        } catch (ConnectionException $e) {
            $msg = Str::limit((string) preg_replace('/\s+/', ' ', PanelHttp::redactText($e->getMessage())), 160, '');
            $this->log($method, $path, $json, null, null, $started, 'Connection failed: '.$msg);
            // Connect-phase failures (DNS, refused) never reached the registrar. A timeout or reset after sending might have.
            $beforeSend = (bool) preg_match('/cURL error (6|7|35|60)\b|could not resolve|connection refused/i', $e->getMessage());
            if ($mutating && ! $beforeSend) {
                throw RegistrarException::ambiguous("{$this->label} did not answer in time, so the outcome of this request is unknown.");
            }
            throw RegistrarException::transient("Could not reach {$this->label}: {$msg}");
        }
        $this->log($method, $path, $json, $response->status(), $response->body(), $started, null);

        $status = $response->status();
        if ($status === 429) {
            $wait = min(max((int) $response->header('Retry-After'), 1) ?: 60, 3600);
            $reset = (int) $response->header('X-RateLimit-Reset');
            $wait = $reset > time() ? min($reset - time(), 3600) : $wait;
            ProviderRateLimiter::backOff($this->account, $wait);
            throw RegistrarException::rateLimited($wait, $this->label);
        }
        if (in_array($status, $tolerate, true)) {
            return $response;
        }
        if ($status === 401 || $status === 403) {
            throw RegistrarException::config("{$this->label} refused the credentials (HTTP {$status}). Check the API token, the account id and the token's permissions.", $status);
        }
        if ($status === 408 || $status >= 500) {
            if ($mutating) {
                throw RegistrarException::ambiguous("{$this->label} answered HTTP {$status} to a change request, so its outcome is unknown.");
            }
            throw RegistrarException::transient("{$this->label} returned HTTP {$status}.", $status);
        }
        if ($status >= 300 && $status < 400) {
            throw RegistrarException::config("{$this->label} answered with a redirect (HTTP {$status}). Check the endpoint address.", $status);
        }

        return $response;
    }

    /** @param array<array-key, mixed>|null $body */
    private function log(string $method, string $path, ?array $body, ?int $status, ?string $responseBody, int|float $started, ?string $error): void
    {
        DB::table('domain_operation_logs')->insert([
            'id' => strtolower((string) Str::ulid()), 'domain_operation_id' => self::$operationId, 'provider_account_id' => $this->account->id, 'attempt' => self::$attempt,
            'method' => $method, 'url' => Str::limit($path, 490, ''), 'status_code' => $status, 'duration_ms' => (int) round((hrtime(true) - $started) / 1e6),
            // auth codes are redacted by key name; the transfer body carries one
            'request_excerpt' => $body ? Str::limit((string) json_encode(PanelHttp::redact(isset($body['auth_code']) ? array_replace($body, ['auth_code' => '[redacted]']) : $body), JSON_UNESCAPED_SLASHES), 2000, '') : null,
            'response_excerpt' => $responseBody !== null ? Str::limit(PanelHttp::redactText($responseBody), 2000, '') : null, 'error' => $error, 'created_at' => now(),
        ]);
    }
}

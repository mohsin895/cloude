<?php

declare(strict_types=1);

namespace App\Modules\EmailServices\Mailbox;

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
 * HTTPS to one mailbox platform with our own request budget first, fixed timeouts, TLS verification, no redirects, and one
 * redacted row in mail_operation_logs per call. Passwords are redacted by key name before anything is stored; a response
 * body never carries one. Credentials never leave this class.
 */
final class MailboxHttp
{
    public static ?string $operationId = null;

    public static int $attempt = 0;

    private const SECRET_KEYS = ['password', 'password2', 'password1', 'pass', 'api_key', 'apikey', 'token'];

    public function __construct(private readonly ProviderAccount $account, private readonly string $label = 'The mail platform') {}

    public function base(): string
    {
        $endpoint = trim((string) $this->account->endpoint);
        if ($endpoint === '') {
            throw MailException::config("{$this->label} has no endpoint address configured.");
        }
        if (! preg_match('#^https?://#i', $endpoint)) {
            $endpoint = 'https://'.$endpoint;
        }
        $p = parse_url($endpoint) ?: [];
        $scheme = ($p['scheme'] ?? 'https') === 'http' && config('nelsis.compute.scheme') === 'http' && ! app()->isProduction() ? 'http' : 'https';

        return $scheme.'://'.($p['host'] ?? '').(isset($p['port']) ? ':'.$p['port'] : '').rtrim((string) ($p['path'] ?? ''), '/');
    }

    /**
     * @param  array<array-key, mixed>|null  $json
     * @param  list<int>  $tolerate
     * @param  bool  $mutating  the outcome is unknown if the connection dies after the request was sent
     */
    public function request(string $method, string $path, ?array $json = null, string $apiKey = '', array $tolerate = [], bool $mutating = false): Response
    {
        try {
            ProviderHttp::assertSafeEndpoint($this->base());
        } catch (ComputeException $e) {
            throw MailException::config($e->getMessage());
        }
        try {
            ProviderRateLimiter::acquire($this->account);
        } catch (ComputeException $e) {
            throw MailException::rateLimited(max(1, (int) ($e->retryAfter ?? 30)), $this->label);
        }
        $verify = $this->account->verify_tls || ! (bool) config('nelsis.compute.allow_insecure_tls');
        $req = Http::withHeaders(['X-API-Key' => $apiKey, 'Accept' => 'application/json', 'User-Agent' => 'NelsisCloud/1.0 (+email)'])
            ->baseUrl($this->base())->timeout((int) config('nelsis.email.timeout', 45))->connectTimeout(10)
            ->withOptions(['verify' => $verify, 'allow_redirects' => false]);
        $started = hrtime(true);
        try {
            $response = $json !== null ? $req->asJson()->send($method, $path, ['json' => $json]) : $req->send($method, $path);
        } catch (ConnectionException $e) {
            $msg = Str::limit((string) preg_replace('/\s+/', ' ', PanelHttp::redactText($e->getMessage())), 160, '');
            $this->log($method, $path, $json, null, null, $started, 'Connection failed: '.$msg);
            $beforeSend = (bool) preg_match('/cURL error (6|7|35|60)\b|could not resolve|connection refused/i', $e->getMessage());
            if ($mutating && ! $beforeSend) {
                throw MailException::ambiguous("{$this->label} did not answer in time, so the outcome of this request is unknown.");
            }
            throw MailException::transient("Could not reach {$this->label}: {$msg}");
        }
        $this->log($method, $path, $json, $response->status(), $response->body(), $started, null);

        $status = $response->status();
        if ($status === 429) {
            $wait = min(max((int) $response->header('Retry-After'), 1) ?: 60, 3600);
            ProviderRateLimiter::backOff($this->account, $wait);
            throw MailException::rateLimited($wait, $this->label);
        }
        if (in_array($status, $tolerate, true)) {
            return $response;
        }
        if ($status === 401 || $status === 403) {
            throw MailException::config("{$this->label} refused the API key (HTTP {$status}). Check the key, that it is read-write, and that this server's address is on its allow list.", $status);
        }
        if ($status === 408 || $status >= 500) {
            if ($mutating) {
                throw MailException::ambiguous("{$this->label} answered HTTP {$status} to a change request, so its outcome is unknown.");
            }
            throw MailException::transient("{$this->label} returned HTTP {$status}.", $status);
        }
        if ($status >= 300 && $status < 400) {
            throw MailException::config("{$this->label} answered with a redirect (HTTP {$status}). Check the endpoint address.", $status);
        }

        return $response;
    }

    /** @param array<array-key, mixed> $data @return array<array-key, mixed> */
    public static function scrub(array $data): array
    {
        foreach ($data as $k => $v) {
            if (is_string($k) && in_array(strtolower($k), self::SECRET_KEYS, true)) {
                $data[$k] = '[redacted]';
            } elseif (is_array($v)) {
                $data[$k] = self::scrub($v);
            }
        }

        return $data;
    }

    /** @param array<array-key, mixed>|null $body */
    private function log(string $method, string $path, ?array $body, ?int $status, ?string $responseBody, int|float $started, ?string $error): void
    {
        DB::table('mail_operation_logs')->insert([
            'id' => strtolower((string) Str::ulid()), 'mail_operation_id' => self::$operationId, 'provider_account_id' => $this->account->id, 'attempt' => self::$attempt,
            'method' => $method, 'url' => Str::limit($path, 490, ''), 'status_code' => $status, 'duration_ms' => (int) round((hrtime(true) - $started) / 1e6),
            'request_excerpt' => $body ? Str::limit((string) json_encode(PanelHttp::redact(self::scrub($body)), JSON_UNESCAPED_SLASHES), 2000, '') : null,
            'response_excerpt' => $responseBody !== null ? Str::limit(PanelHttp::redactText($responseBody), 2000, '') : null, 'error' => $error, 'created_at' => now(),
        ]);
    }
}

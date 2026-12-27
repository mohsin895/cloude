<?php

declare(strict_types=1);

namespace App\Modules\Hosting\Panels;

use App\Modules\Hosting\Models\HostingServer;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * HTTPS to one panel: fixed timeouts, TLS verification unless staff turned it off for that server, no
 * redirects, and one redacted row in hosting_operation_logs per attempt. HTTP failures are classified
 * for the retry queue: network errors, timeouts, 408, 429 and 5xx are transient; 401/403 are a
 * configuration problem; other 4xx are permanent.
 */
final class PanelHttp
{
    /** Keys whose values never reach a log. */
    private const SECRET = '/(pass(word|wd)?\d?|token|secret|api[_-]?key|key|cert(ificate)?|cabundle|private[_-]?key|crt|authorization)/i';

    /** The operation and attempt the next calls belong to (set by the operation runner). */
    public static ?string $operationId = null;

    public static int $attempt = 0;

    public function __construct(private readonly HostingServer $server) {}

    /** @param array<string, string> $headers */
    public function client(array $headers = []): PendingRequest
    {
        $verify = $this->server->verify_tls || ! (bool) config('nelsis.hosting.allow_insecure_tls');

        return Http::withHeaders($headers + ['Accept' => 'application/json', 'User-Agent' => 'NelsisCloud/1.0 (+hosting-automation)'])
            ->baseUrl($this->server->baseUrl())
            ->timeout((int) config('nelsis.hosting.timeout', 60))->connectTimeout(10)
            ->withOptions(['verify' => $verify, 'allow_redirects' => false]);
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>|null  $form  form body (application/x-www-form-urlencoded)
     * @param  array<string, mixed>|list<mixed>|null  $json  JSON body
     * @param  array<string, string>  $headers
     */
    public function send(string $method, string $path, array $query = [], ?array $form = null, ?array $json = null, array $headers = [], bool $redirectIsAnswer = false): Response
    {
        $started = hrtime(true);
        $url = $path.($query ? '?'.http_build_query($query) : '');
        $request = $this->client($headers);
        try {
            $response = match (true) {
                $form !== null => $request->asForm()->send($method, $url, ['form_params' => $form]),
                $json !== null => $request->asJson()->send($method, $url, ['json' => $json]),
                default => $request->send($method, $url),
            };
        } catch (ConnectionException $e) {
            $this->log($method, $path, $query, $form ?? $json, null, null, $started, 'Connection failed: '.self::redactText($e->getMessage()));
            throw PanelException::transient('Could not reach the panel at '.$this->server->hostname.': '.self::shortError($e->getMessage()));
        }
        $this->log($method, $path, $query, $form ?? $json, $response->status(), $response->body(), $started, null);

        $status = $response->status();
        if ($status === 401 || $status === 403) {
            throw PanelException::config("The panel refused the credentials (HTTP {$status}). Check the API token and its permissions.", $status);
        }
        if ($status === 408 || $status === 429 || $status >= 500) {
            throw PanelException::transient("The panel returned HTTP {$status}.", $status);
        }
        if ($status >= 300 && $status < 400 && ! $redirectIsAnswer) {
            throw PanelException::config("The panel answered with a redirect (HTTP {$status}). Check the hostname and port.", $status);
        }

        return $response;
    }

    /** @param array<string, mixed>|list<mixed>|null $body */
    private function log(string $method, string $path, array $query, ?array $body, ?int $status, ?string $responseBody, int|float $started, ?string $error): void
    {
        DB::table('hosting_operation_logs')->insert([
            'id' => strtolower((string) Str::ulid()), 'hosting_operation_id' => self::$operationId, 'hosting_server_id' => $this->server->id, 'attempt' => self::$attempt,
            'method' => $method, 'url' => Str::limit($path.($query ? '?'.http_build_query(self::redact($query)) : ''), 490, ''),
            'status_code' => $status, 'duration_ms' => (int) round((hrtime(true) - $started) / 1e6),
            'request_excerpt' => $body ? Str::limit((string) json_encode(self::redact($body), JSON_UNESCAPED_SLASHES), 2000) : null,
            'response_excerpt' => $responseBody !== null ? Str::limit(self::redactText($responseBody), 2000) : null,
            'error' => $error, 'created_at' => now(),
        ]);
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public static function redact(array $data): array
    {
        foreach ($data as $k => $v) {
            if (is_string($k) && preg_match(self::SECRET, $k)) {
                $data[$k] = '[redacted]';
            } elseif (is_array($v)) {
                $data[$k] = self::redact($v);
            } elseif (is_string($v) && $k === 'params') {
                $data[$k] = '[redacted]';
            }
        }
        // Plesk CLI calls pass flags and values as a list: hide the value after any password-like flag.
        if (array_is_list($data)) {
            foreach ($data as $i => $v) {
                if (is_string($v) && preg_match('/^-+(passwd|password)$/i', $v) && isset($data[$i + 1])) {
                    $data[$i + 1] = '[redacted]';
                }
            }
        }

        return $data;
    }

    public static function redactText(string $text): string
    {
        $text = (string) preg_replace('/("(?:[a-z_]*(?:pass(?:word|wd)?|token|secret|key|cert|certificate|cabundle))"\s*:\s*)"[^"]*"/i', '$1"[redacted]"', $text);
        $text = (string) preg_replace('/((?:^|[&?])[a-z_]*(?:pass(?:word|wd)?\d?|token|secret|key)=)[^&\s]*/i', '$1[redacted]', $text);

        return (string) preg_replace('/-----BEGIN [A-Z ]+-----.*?-----END [A-Z ]+-----/s', '[redacted PEM]', $text);
    }

    private static function shortError(string $message): string
    {
        return Str::limit((string) preg_replace('/\s+/', ' ', self::redactText($message)), 200);
    }
}

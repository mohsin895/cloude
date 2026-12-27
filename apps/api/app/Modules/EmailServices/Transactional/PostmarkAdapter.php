<?php

declare(strict_types=1);

namespace App\Modules\EmailServices\Transactional;

use App\Modules\Compute\Providers\ComputeException;
use App\Modules\Compute\Providers\ProviderHttp;
use App\Modules\Compute\Providers\ProviderRateLimiter;
use App\Modules\EmailServices\Mailbox\MailException;
use App\Modules\Providers\Models\ProviderAccount;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Postmark over HTTPS. Sending uses the server token (X-Postmark-Server-Token, POST /email); sending-domain management uses the
 * account token (X-Postmark-Account-Token, /domains). Postmark signs no webhooks, so the receiving URL carries a secret and the
 * payload is only ever used for monitoring and suppression, never to prove anything. Not yet run against a live Postmark account.
 *
 * Credentials: server_token (required to send), account_token (optional, for sending-domain checks), webhook_secret.
 * Settings: from_address, from_name, priority, message_stream (default "outbound").
 */
final class PostmarkAdapter implements TransactionalAdapter
{
    private const BASE = 'https://api.postmarkapp.com';

    public function __construct(private readonly ProviderAccount $account) {}

    public function capabilities(): array
    {
        return ['send' => true, 'domains' => $this->cred('account_token') !== '', 'webhooks' => true];
    }

    public function verify(): array
    {
        // GET /server returns the server the token belongs to; it changes nothing.
        $r = $this->call('GET', '/server', null, 'server');
        $j = (array) $r->json();
        if ($r->status() !== 200) {
            throw MailException::config('Postmark did not accept the server token (HTTP '.$r->status().').', $r->status());
        }

        return ['detail' => 'Connected to Postmark server "'.Str::limit((string) ($j['Name'] ?? 'unknown'), 60, '').'".'];
    }

    public function send(OutboundMail $m): array
    {
        $body = array_filter([
            'From' => $m->fromName ? sprintf('"%s" <%s>', str_replace('"', '', $m->fromName), $m->from) : $m->from,
            'To' => $m->to, 'Subject' => $m->subject, 'TextBody' => $m->text, 'HtmlBody' => $m->html, 'ReplyTo' => $m->replyTo,
            'Tag' => Str::limit($m->category, 1000, ''), 'MessageStream' => (string) (((array) $this->account->settings)['message_stream'] ?? 'outbound'), 'TrackOpens' => false,
            'Headers' => array_map(fn ($k, $v) => ['Name' => $k, 'Value' => $v], array_keys($m->headers), array_values($m->headers)) ?: null,
        ], fn ($v) => $v !== null && $v !== '');
        $r = $this->call('POST', '/email', $body, 'server', true);
        $j = (array) $r->json();
        $code = (int) ($j['ErrorCode'] ?? ($r->status() === 200 ? 0 : -1));
        if ($r->status() === 200 && $code === 0) {
            return ['id' => isset($j['MessageID']) ? (string) $j['MessageID'] : null];
        }
        $msg = Str::limit((string) ($j['Message'] ?? 'Postmark refused the message.'), 200, '');
        if ($r->status() === 401 || $code === 10) {
            throw MailException::config('Postmark rejected the server token.', 401);
        }
        if ($code === 406) {
            throw MailException::permanent('Postmark has deactivated this recipient: '.$msg, 422, 'inactive_recipient');
        }
        if (in_array($code, [405, 403, 400], true) && str_contains(strtolower($msg), 'sender signature')) {
            throw MailException::config('Postmark does not allow this sender address: '.$msg, 422);
        }
        throw MailException::permanent('Postmark refused the message: '.$msg, $r->status(), (string) $code);
    }

    public function readSendingDomain(string $domain): ?array
    {
        $list = (array) $this->call('GET', '/domains?count=500&offset=0', null, 'account')->json();
        foreach ((array) ($list['Domains'] ?? []) as $d) {
            if (is_array($d) && strcasecmp((string) ($d['Name'] ?? ''), $domain) === 0) {
                return $this->domain((array) $this->call('GET', '/domains/'.(int) $d['ID'], null, 'account')->json());
            }
        }

        return null;
    }

    public function createSendingDomain(string $domain): array
    {
        $r = $this->call('POST', '/domains', ['Name' => $domain, 'ReturnPathDomain' => 'pm-bounces.'.$domain], 'account', true);
        $j = (array) $r->json();
        if ($r->status() !== 200 || ! isset($j['ID'])) {
            throw MailException::permanent('Postmark refused the sending domain: '.Str::limit((string) ($j['Message'] ?? 'unknown error'), 200, ''), $r->status());
        }

        return $this->domain($j);
    }

    public function verifySendingDomain(string $ref): array
    {
        $this->call('PUT', '/domains/'.(int) $ref.'/verifyDkim', null, 'account', true);
        $this->call('PUT', '/domains/'.(int) $ref.'/verifyReturnPath', null, 'account', true);
        $d = $this->domain((array) $this->call('GET', '/domains/'.(int) $ref, null, 'account')->json());

        return ['dkim_verified' => $d['dkim_verified'], 'return_path_verified' => $d['return_path_verified']];
    }

    public function parseWebhook(array $p): ?array
    {
        $type = (string) ($p['RecordType'] ?? '');
        $event = match ($type) {
            'Delivery' => 'delivered', 'Bounce' => 'bounced', 'SpamComplaint' => 'complaint', default => null
        };
        if ($event === null) {
            return null;
        }
        $recipient = (string) ($p['Recipient'] ?? $p['Email'] ?? '');
        $hard = $event === 'complaint' || ($event === 'bounced' && (in_array((string) ($p['Type'] ?? ''), ['HardBounce', 'BadEmailAddress', 'ManuallyDeactivated'], true) || ($p['Inactive'] ?? false) === true));
        $id = (string) ($p['ID'] ?? '');

        return ['event' => $event, 'recipient' => $recipient !== '' ? Str::limit($recipient, 320, '') : null, 'message_id' => isset($p['MessageID']) ? (string) $p['MessageID'] : null, 'hard' => $hard,
            'detail' => isset($p['Description']) ? Str::limit((string) $p['Description'], 300, '') : null, 'id' => $type.':'.($id !== '' ? $id : (string) ($p['MessageID'] ?? '').':'.(string) ($p['DeliveredAt'] ?? $p['BouncedAt'] ?? '')),
            'occurred_at' => isset($p['DeliveredAt']) || isset($p['BouncedAt']) ? (string) ($p['DeliveredAt'] ?? $p['BouncedAt']) : null];
    }

    /** @param array<string, mixed> $j @return array{ref: string, dkim_host: ?string, dkim_value: ?string, return_path_host: ?string, return_path_value: ?string, dkim_verified: bool, return_path_verified: bool} */
    private function domain(array $j): array
    {
        $verified = (bool) ($j['DKIMVerified'] ?? false);
        // until DKIM is verified Postmark shows the key to publish as "pending"; after, the live one
        $host = $verified ? ($j['DKIMHost'] ?? null) : ($j['DKIMPendingHost'] ?: ($j['DKIMHost'] ?? null));
        $value = $verified ? ($j['DKIMTextValue'] ?? null) : ($j['DKIMPendingTextValue'] ?: ($j['DKIMTextValue'] ?? null));

        return ['ref' => (string) ($j['ID'] ?? ''), 'dkim_host' => $host ?: null, 'dkim_value' => $value ?: null, 'return_path_host' => ($j['ReturnPathDomain'] ?? null) ?: null,
            'return_path_value' => ($j['ReturnPathDomainCNAMEValue'] ?? null) ?: null, 'dkim_verified' => $verified, 'return_path_verified' => (bool) ($j['ReturnPathDomainVerified'] ?? false)];
    }

    private function cred(string $k): string
    {
        return (string) (((array) $this->account->credentials)[$k] ?? '');
    }

    /** @param array<array-key, mixed>|null $json */
    private function call(string $method, string $path, ?array $json, string $token, bool $mutating = false): Response
    {
        $key = $token === 'account' ? 'account_token' : 'server_token';
        if ($this->cred($key) === '') {
            throw MailException::config('Postmark has no '.str_replace('_', ' ', $key).' configured.');
        }
        try {
            ProviderHttp::assertSafeEndpoint(self::BASE);
        } catch (ComputeException $e) {
            throw MailException::config($e->getMessage());
        }
        try {
            ProviderRateLimiter::acquire($this->account);
        } catch (ComputeException $e) {
            throw MailException::rateLimited(max(1, (int) ($e->retryAfter ?? 30)), 'Postmark');
        }
        $req = Http::withHeaders([$token === 'account' ? 'X-Postmark-Account-Token' : 'X-Postmark-Server-Token' => $this->cred($key), 'Accept' => 'application/json', 'User-Agent' => 'NelsisCloud/1.0 (+email)'])
            ->baseUrl(self::BASE)->timeout((int) config('nelsis.email.timeout', 45))->connectTimeout(10)->withOptions(['allow_redirects' => false]);
        try {
            $r = $json !== null ? $req->asJson()->send($method, $path, ['json' => $json]) : $req->send($method, $path);
        } catch (ConnectionException $e) {
            $before = (bool) preg_match('/cURL error (6|7|35|60)\b|could not resolve|connection refused/i', $e->getMessage());
            throw $mutating && ! $before ? MailException::ambiguous('Postmark did not answer in time, so it is unknown whether the request was applied.') : MailException::transient('Could not reach Postmark.');
        }
        if ($r->status() === 429) {
            $w = min(max((int) $r->header('Retry-After'), 1) ?: 60, 3600);
            ProviderRateLimiter::backOff($this->account, $w);
            throw MailException::rateLimited($w, 'Postmark');
        }
        if ($r->status() === 401 || $r->status() === 403) {
            throw MailException::config("Postmark refused the {$key} (HTTP {$r->status()}).", $r->status());
        }
        if ($r->status() >= 500 || $r->status() === 408) {
            throw $mutating ? MailException::ambiguous("Postmark answered HTTP {$r->status()}; it is unknown whether the request was applied.") : MailException::transient("Postmark returned HTTP {$r->status()}.", $r->status());
        }

        return $r;
    }
}

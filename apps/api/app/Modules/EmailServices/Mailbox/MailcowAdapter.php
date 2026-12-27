<?php

declare(strict_types=1);

namespace App\Modules\EmailServices\Mailbox;

use App\Modules\Providers\Models\ProviderAccount;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;

/**
 * Mailcow (mailcow-dockerized) over its REST API: X-API-Key header, JSON bodies, /api/v1/{get|add|edit|delete}/... Endpoints and
 * field names come from Mailcow's published OpenAPI document. Mailcow answers HTTP 200 even when it refuses a change, with a
 * list of {type: success|danger|error, msg: [code, ...]} items, so every change is checked by its own "type" and nothing is
 * assumed from the HTTP status alone. Not yet run against a live Mailcow server: see docs/email/providers.md for what is verified.
 *
 * Credentials (encrypted on the provider account): api_key (read-write). Settings: mail_host (the name customers point MX/IMAP/SMTP
 * at). The endpoint is the Mailcow UI address.
 */
final class MailcowAdapter implements MailboxProviderAdapter
{
    private const LABEL = 'The Mailcow server';

    private MailboxHttp $http;

    public function __construct(private readonly ProviderAccount $account)
    {
        $this->http = new MailboxHttp($account, self::LABEL);
    }

    public function capabilities(): array
    {
        return ['domains' => true, 'mailboxes' => true, 'quota' => true, 'password' => true, 'suspend' => true, 'dkim' => true, 'spam' => true, 'sender_lists' => true,
            'migration' => true, 'queue' => true, 'quarantine' => true];
    }

    public function verify(): array
    {
        $r = $this->get('get/status/version');
        $v = is_array($r) ? (string) ($r['version'] ?? '') : '';
        // A read-only key can read the version but cannot add anything: confirm the key can read domains too.
        $this->get('get/domain/all');

        return ['detail' => 'Connected to Mailcow'.($v !== '' ? " {$v}" : '').'. The key can read; write access is confirmed on the first change.', 'version' => $v !== '' ? $v : null];
    }

    public function readDomain(string $domain): ?array
    {
        $d = $this->get('get/domain/'.rawurlencode($domain));
        if (! is_array($d) || ! isset($d['domain_name'])) {
            return null;
        }

        return ['active' => (int) ($d['active'] ?? 0) === 1, 'mailboxes' => (int) ($d['mboxes_in_domain'] ?? 0), 'bytes_used' => (int) ($d['quota_used_in_domain'] ?? 0)];
    }

    public function createDomain(string $domain, array $limits): void
    {
        $this->change('add/domain', [
            'domain' => $domain, 'description' => Str::limit($limits['description'] ?? 'NELSIS CLOUD', 80, ''), 'active' => 1, 'aliases' => 400, 'mailboxes' => $limits['mailboxes'],
            'quota' => $limits['quota_mb'], 'maxquota' => $limits['max_mailbox_mb'], 'defquota' => $limits['default_mailbox_mb'],
            'relay_all_recipients' => 0, 'backupmx' => 0, 'gal' => 0, 'restart_sogo' => 1,
        ], ['object_exists']);
    }

    public function deleteDomain(string $domain): void
    {
        $this->change('delete/domain', [$domain], ['domain_not_found']);
    }

    public function readDkim(string $domain, string $selector): ?array
    {
        $k = $this->get('get/dkim/'.rawurlencode($domain));
        if (! is_array($k) || empty($k['pubkey'])) {
            return null;
        }

        return ['selector' => (string) ($k['dkim_selector'] ?? $selector), 'public_key' => (string) $k['pubkey'], 'txt' => (string) ($k['dkim_txt'] ?? '')];
    }

    public function createDkim(string $domain, string $selector, int $bits): void
    {
        $this->change('add/dkim', ['domains' => $domain, 'dkim_selector' => $selector, 'key_size' => $bits], ['dkim_domain_or_sel_exists']);
    }

    public function readMailbox(string $address): ?array
    {
        $m = $this->get('get/mailbox/'.rawurlencode($address));
        if (! is_array($m) || ! isset($m['username'])) {
            return null;
        }

        // Mailcow reports quota figures in bytes (unverified against a live server: see docs/email/providers.md).
        return ['address' => (string) $m['username'], 'active' => (int) ($m['active'] ?? 0) === 1, 'quota_mb' => (int) round(((float) ($m['quota'] ?? 0)) / 1048576),
            'used_bytes' => (int) ($m['quota_used'] ?? 0), 'messages' => (int) ($m['messages'] ?? 0), 'name' => (string) ($m['name'] ?? '')];
    }

    public function createMailbox(array $spec): void
    {
        $this->change('add/mailbox', [
            'local_part' => $spec['local_part'], 'domain' => $spec['domain'], 'name' => $spec['name'], 'password' => $spec['password'], 'password2' => $spec['password'], 'quota' => $spec['quota_mb'],
            'active' => 1, 'force_pw_update' => $spec['force_password_change'] ? 1 : 0, 'tls_enforce_in' => 1, 'tls_enforce_out' => 1,
        ], ['object_exists']);
    }

    public function setMailboxActive(string $address, bool $active): void
    {
        $this->change('edit/mailbox', ['items' => [$address], 'attr' => ['active' => $active ? 1 : 0]]);
    }

    public function setPassword(string $address, string $password, bool $forceChange): void
    {
        $this->change('edit/mailbox', ['items' => [$address], 'attr' => ['password' => $password, 'password2' => $password, 'force_pw_update' => $forceChange ? 1 : 0]]);
    }

    public function setQuota(string $address, int $quotaMb): void
    {
        $this->change('edit/mailbox', ['items' => [$address], 'attr' => ['quota' => $quotaMb]]);
    }

    public function deleteMailbox(string $address): void
    {
        $this->change('delete/mailbox', [$address], ['mailbox_invalid', 'object_not_found']);
    }

    public function setSpamScore(string $address, string $score): void
    {
        $this->change('edit/spam-score', ['items' => [$address], 'attr' => ['spam_score' => $score]]);
    }

    public function setSenderList(string $domain, string $list, array $entries): void
    {
        $want = array_values(array_unique(array_map(fn (string $e) => str_contains($e, '@') ? strtolower($e) : '*@'.strtolower($e), $entries)));
        $have = $this->get("get/policy_{$list}_domain/".rawurlencode($domain));
        $have = is_array($have) ? array_values(array_filter($have, fn ($i) => is_array($i) && isset($i['prefid'], $i['value']))) : [];
        $keep = [];
        $remove = [];
        foreach ($have as $h) {
            in_array(strtolower((string) $h['value']), $want, true) ? $keep[] = strtolower((string) $h['value']) : $remove[] = (string) $h['prefid'];
        }
        if ($remove !== []) {
            $this->change('delete/domain-policy', ['items' => $remove]);
        }
        foreach (array_diff($want, $keep) as $entry) {
            $this->change('add/domain-policy', ['domain' => $domain, 'object_from' => $entry, 'object_list' => $list]);
        }
    }

    public function quarantine(string $domain, int $limit = 50): array
    {
        $items = $this->get('get/quarantine/all');
        $out = [];
        foreach (is_array($items) ? $items : [] as $q) {
            if (! is_array($q) || ! str_ends_with(strtolower((string) ($q['rcpt'] ?? '')), '@'.strtolower($domain))) {
                continue;
            }
            $out[] = ['id' => (string) ($q['id'] ?? ''), 'from' => (string) ($q['sender'] ?? ''), 'to' => (string) ($q['rcpt'] ?? ''), 'subject' => Str::limit((string) ($q['subject'] ?? ''), 200, ''),
                'score' => (float) ($q['score'] ?? 0), 'created_at' => isset($q['created']) ? date('c', (int) $q['created']) : null];
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    public function queue(): array
    {
        $q = $this->get('get/mailq/all');
        $q = is_array($q) ? array_values(array_filter($q, 'is_array')) : [];

        return ['total' => count($q), 'deferred' => count(array_filter($q, fn ($i) => ($i['queue_name'] ?? '') === 'deferred'))];
    }

    public function createSyncJob(string $address, array $spec): string
    {
        $enc = $spec['encryption'] === 'tls' ? 'TLS' : 'SSL';
        $this->change('add/syncjob', [
            'username' => $address, 'host1' => $spec['host'], 'port1' => (string) $spec['port'], 'user1' => $spec['user'], 'password1' => $spec['password'], 'enc1' => $enc,
            'mins_interval' => (string) $spec['interval_minutes'], 'subfolder2' => '', 'maxage' => '0', 'maxbytespersecond' => '0', 'timeout1' => '600', 'timeout2' => '600',
            'exclude' => '(?i)spam|(?i)junk', 'custom_params' => '', 'delete2duplicates' => '1', 'delete1' => $spec['delete_from_source'] ? '1' : '0', 'delete2' => '0', 'automap' => '1',
            'skipcrossduplicates' => '0', 'subscribeall' => '0', 'active' => '1',
        ]);
        // The add call does not return the job's id, so find it by its source: newest job into this mailbox for this account.
        $jobs = array_filter($this->readSyncJobs($address), fn ($j) => strcasecmp($j['host'], $spec['host']) === 0 && strcasecmp($j['user'], $spec['user']) === 0);
        $ref = $jobs ? (string) max(array_map(fn ($j) => (int) $j['ref'], $jobs)) : '';
        if ($ref === '') {
            throw MailException::ambiguous('Mailcow accepted the migration job but it is not listed yet, so its id is unknown.');
        }

        return $ref;
    }

    public function readSyncJobs(string $address): array
    {
        $rows = $this->get('get/syncjobs/all/no_log');
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $j) {
            if (! is_array($j) || (isset($j['user2']) && strcasecmp((string) $j['user2'], $address) !== 0)) {
                continue;
            }
            $out[] = ['ref' => (string) ($j['id'] ?? ''), 'host' => (string) ($j['host1'] ?? ''), 'user' => (string) ($j['user1'] ?? ''), 'active' => (int) ($j['active'] ?? 0) === 1,
                'running' => (int) ($j['is_running'] ?? 0) === 1, 'last_run' => isset($j['last_run']) ? (string) $j['last_run'] : null, 'message' => isset($j['success']) ? ((int) $j['success'] === 1 ? 'Last run succeeded' : 'Last run reported a problem') : null];
        }

        return $out;
    }

    public function deleteSyncJob(string $ref): void
    {
        $this->change('delete/syncjob', [$ref], ['syncjob_invalid']);
    }

    /** @return mixed decoded JSON */
    private function get(string $path): mixed
    {
        $r = $this->http->request('GET', '/api/v1/'.$path, null, $this->key());
        if ($r->status() >= 400) {
            throw MailException::permanent(self::LABEL.' refused this read (HTTP '.$r->status().').', $r->status());
        }
        $j = $r->json();
        // authentication failures can also arrive as HTTP 200 with {type:error,msg:"authentication failed"}
        if (is_array($j) && ($j['type'] ?? null) === 'error' && str_contains(strtolower(is_string($j['msg'] ?? null) ? $j['msg'] : ''), 'authentication')) {
            throw MailException::config(self::LABEL.' refused the API key. Check the key, that it is read-write, and that this server\'s address is on its allow list.', 401);
        }

        return $j;
    }

    /** @param array<array-key, mixed> $body @param list<string> $tolerate message codes that mean "already in that state" */
    private function change(string $path, array $body, array $tolerate = []): void
    {
        $r = $this->http->request('POST', '/api/v1/'.$path, $body, $this->key(), [], true);
        $this->assertOk($r, $tolerate);
    }

    /** @param list<string> $tolerate */
    private function assertOk(Response $r, array $tolerate): void
    {
        if ($r->status() >= 400) {
            throw MailException::permanent(self::LABEL.' refused this change (HTTP '.$r->status().').', $r->status());
        }
        $j = $r->json();
        $items = is_array($j) && isset($j['type']) ? [$j] : (is_array($j) ? $j : []);
        if ($items === []) {
            throw MailException::ambiguous(self::LABEL.' answered without a result, so the outcome is unknown.');
        }
        foreach ($items as $i) {
            $type = is_array($i) ? (string) ($i['type'] ?? '') : '';
            if ($type === 'success') {
                continue;
            }
            $msg = is_array($i) ? ($i['msg'] ?? '') : '';
            $code = is_array($msg) ? (string) ($msg[0] ?? '') : (string) $msg;
            if (in_array($code, $tolerate, true)) {
                continue;
            }
            if (str_contains(strtolower($code), 'authentication')) {
                throw MailException::config(self::LABEL.' refused the API key.', 401);
            }
            throw MailException::permanent($this->explain($code), null, $code);
        }
    }

    private function explain(string $code): string
    {
        return match ($code) {
            'password_complexity' => 'The mail platform rejected the password. Use a longer password with letters, digits and symbols.',
            'object_exists' => 'That address already exists on the mail platform.',
            'domain_not_found' => 'The domain does not exist on the mail platform yet.',
            'access_denied' => 'The mail platform API key is not allowed to make this change (it may be read-only).',
            'mailbox_quota_exceeds_domain_quota', 'mailbox_quota_left_exceeded' => 'This quota is larger than the space left for the domain on the mail platform.',
            'domain_quota_m_in_use' => 'The domain quota is smaller than the space already in use.',
            'max_mailbox_exceeded' => 'The domain has reached its mailbox limit on the mail platform.',
            default => 'The mail platform refused this change'.($code !== '' ? ' ('.Str::limit(preg_replace('/[^a-zA-Z0-9_\- ]/', '', $code), 60, '').')' : '').'.',
        };
    }

    private function key(): string
    {
        $k = (string) (((array) $this->account->credentials)['api_key'] ?? '');
        if ($k === '') {
            throw MailException::config('The Mailcow account has no API key.');
        }

        return $k;
    }
}

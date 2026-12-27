<?php

declare(strict_types=1);

namespace App\Modules\Domains\Registrar;

use App\Modules\Providers\Models\ProviderAccount;
use Illuminate\Http\Client\Response;

/**
 * DNSimple API v2 (https://developer.dnsimple.com/v2/). Endpoints and field names are taken from DNSimple's
 * official Go SDK source and their registrar / transfer-lock documentation pages; see docs/domains/registrars.md for
 * the list of what was verified and what was not. This adapter has NOT been run against a live DNSimple account.
 *
 * Credentials (provider account, write-only): api_token (an account or user access token) and account_id.
 * Endpoint defaults to https://api.dnsimple.com; set https://api.sandbox.dnsimple.com for the sandbox.
 */
final class DnsimpleAdapter implements RegistrarAdapter
{
    private readonly RegistrarHttp $http;

    private readonly string $token;

    private readonly string $acct;

    public function __construct(private readonly ProviderAccount $account)
    {
        $c = (array) $account->credentials;
        $this->token = (string) ($c['api_token'] ?? '');
        $this->acct = (string) ($c['account_id'] ?? '');
        $this->http = new RegistrarHttp($account, 'https://api.dnsimple.com', 'DNSimple');
    }

    public function key(): string
    {
        return 'dnsimple';
    }

    public function verify(): array
    {
        if ($this->token === '' || ! preg_match('/^\d+$/', $this->acct)) {
            throw RegistrarException::config('The API token and the numeric account id are both required.');
        }
        $r = $this->get('/domains', ['per_page' => 1]);
        $this->expect($r, 'list domains');

        return ['detail' => 'account '.$this->acct.' reachable'];
    }

    public function capabilities(): array
    {
        return [
            'check' => true, 'prices' => true, 'register' => true, 'transfer_in' => true, 'transfer_status' => true, 'transfer_cancel' => true, 'renew' => true,
            'restore' => false, 'contacts_create' => true, 'contacts_update' => false, 'nameservers' => true, 'auto_renew' => true, 'privacy' => true,
            'lock' => true, // "Public Preview" at DNSimple
            'dnssec' => true, 'auth_code_email' => true, 'auth_code_returned' => false, 'dns' => true,
            'webhooks' => true, // delivered unauthenticated: used only as a hint to re-read the domain
        ];
    }

    public function check(string $fqdn): array
    {
        $d = $this->get("/registrar/domains/{$fqdn}/check", tolerate: [400, 422]);
        $data = $d->successful() ? (array) ($d->json('data') ?? []) : [];
        if (! array_key_exists('available', $data)) {
            return ['status' => 'unknown', 'premium' => false];
        }

        return ['status' => $data['available'] ? 'available' : 'taken', 'premium' => (bool) ($data['premium'] ?? false)];
    }

    public function prices(string $fqdn): ?array
    {
        $r = $this->get("/registrar/domains/{$fqdn}/prices", tolerate: [400, 404, 422]);
        if (! $r->successful()) {
            return null;
        }
        $d = (array) $r->json('data');
        $money = fn ($v) => is_numeric($v) ? number_format((float) $v, 2, '.', '') : null;

        return ['registration' => $money($d['registration_price'] ?? null), 'renewal' => $money($d['renewal_price'] ?? null), 'transfer' => $money($d['transfer_price'] ?? null),
            'restore' => $money($d['restore_price'] ?? null), 'premium' => (bool) ($d['premium'] ?? false)];
    }

    public function read(string $fqdn): ?array
    {
        $r = $this->get("/domains/{$fqdn}", tolerate: [404]);
        if ($r->status() === 404) {
            return null;
        }
        $this->expect($r, 'read the domain');
        $d = (array) $r->json('data');
        $state = (string) ($d['state'] ?? '');

        return [
            'fqdn' => strtolower((string) ($d['name'] ?? $fqdn)), 'ref' => isset($d['id']) ? (string) $d['id'] : null,
            'state' => match ($state) {
                'registered' => 'registered', 'hosted' => 'hosted', 'expired' => 'expired', default => 'other'
            }, 'raw_state' => $state,
            'expires_at' => ! empty($d['expires_at']) ? (string) $d['expires_at'] : null,
            'auto_renew' => array_key_exists('auto_renew', $d) ? (bool) $d['auto_renew'] : null,
            'privacy' => array_key_exists('private_whois', $d) ? (bool) $d['private_whois'] : null,
        ];
    }

    public function createContact(array $c): string
    {
        $r = $this->send('POST', '/contacts', array_filter([
            'label' => mb_substr($c['first_name'].' '.$c['last_name'].' '.date('Ymd'), 0, 60),
            'first_name' => $c['first_name'], 'last_name' => $c['last_name'], 'organization_name' => $c['organization'] ?? null, 'email' => $c['email'],
            'phone' => $c['phone'], 'address1' => $c['line1'], 'address2' => $c['line2'] ?? null, 'city' => $c['city'], 'state_province' => $c['region'] ?? null,
            'postal_code' => $c['postal_code'], 'country' => $c['country_code'],
        ], fn ($v) => $v !== null && $v !== ''), mutating: true);
        $this->expect($r, 'create the registrant contact');
        $id = $r->json('data.id');
        if (! $id) {
            throw RegistrarException::permanent('DNSimple did not return a contact id.');
        }

        return (string) $id;
    }

    public function register(string $fqdn, string $contactRef, int $years, bool $privacy, bool $autoRenew): array
    {
        $r = $this->send('POST', "/registrar/domains/{$fqdn}/registrations", ['registrant_id' => (int) $contactRef, 'period' => $years, 'whois_privacy' => $privacy, 'auto_renew' => $autoRenew], mutating: true);
        $this->expect($r, 'register the domain');

        return ['ref' => $this->id($r), 'state' => (string) $r->json('data.state'), 'description' => null];
    }

    public function transferIn(string $fqdn, string $authCode, string $contactRef, bool $privacy, bool $autoRenew): array
    {
        $r = $this->send('POST', "/registrar/domains/{$fqdn}/transfers", ['registrant_id' => (int) $contactRef, 'auth_code' => $authCode, 'whois_privacy' => $privacy, 'auto_renew' => $autoRenew], mutating: true);
        $this->expect($r, 'start the transfer');

        return ['ref' => $this->id($r), 'state' => (string) $r->json('data.state'), 'description' => $r->json('data.status_description')];
    }

    public function transferStatus(string $fqdn, string $ref): ?array
    {
        $r = $this->get("/registrar/domains/{$fqdn}/transfers/{$ref}", tolerate: [404]);
        if ($r->status() === 404) {
            return null;
        }
        $this->expect($r, 'read the transfer');

        return ['ref' => $ref, 'state' => (string) $r->json('data.state'), 'description' => $r->json('data.status_description')];
    }

    public function cancelTransfer(string $fqdn, string $ref): void
    {
        $this->expect($this->send('DELETE', "/registrar/domains/{$fqdn}/transfers/{$ref}", null, mutating: true), 'cancel the transfer');
    }

    public function renew(string $fqdn, int $years): array
    {
        $r = $this->send('POST', "/registrar/domains/{$fqdn}/renewals", ['period' => $years], mutating: true);
        $this->expect($r, 'renew the domain');

        return ['ref' => $this->id($r), 'state' => (string) $r->json('data.state'), 'description' => null];
    }

    public function nameservers(string $fqdn): array
    {
        $r = $this->get("/registrar/domains/{$fqdn}/delegation");
        $this->expect($r, 'read the name servers');

        return array_values(array_map(fn ($n) => strtolower(rtrim((string) $n, '.')), (array) $r->json('data')));
    }

    public function setNameservers(string $fqdn, array $nameservers): void
    {
        $this->expect($this->send('PUT', "/registrar/domains/{$fqdn}/delegation", array_values($nameservers), mutating: true), 'change the name servers');
    }

    public function setAutoRenew(string $fqdn, bool $on): void
    {
        $this->expect($this->send($on ? 'PUT' : 'DELETE', "/registrar/domains/{$fqdn}/auto_renewal", null, mutating: true), 'change auto-renew');
    }

    public function setPrivacy(string $fqdn, bool $on): void
    {
        $this->expect($this->send($on ? 'PUT' : 'DELETE', "/registrar/domains/{$fqdn}/whois_privacy", null, mutating: true), 'change WHOIS privacy');
    }

    public function setLock(string $fqdn, bool $on): void
    {
        $this->expect($this->send($on ? 'POST' : 'DELETE', "/registrar/domains/{$fqdn}/transfer_lock", null, mutating: true), 'change the transfer lock');
    }

    public function dnssec(string $fqdn): bool
    {
        $r = $this->get("/domains/{$fqdn}/dnssec", tolerate: [404, 400]);

        return $r->successful() && (bool) $r->json('data.enabled');
    }

    public function setDnssec(string $fqdn, bool $on): void
    {
        $this->expect($this->send($on ? 'POST' : 'DELETE', "/domains/{$fqdn}/dnssec", null, mutating: true), 'change DNSSEC');
    }

    public function authorizeTransferOut(string $fqdn): void
    {
        $this->expect($this->send('POST', "/registrar/domains/{$fqdn}/authorize_transfer_out", null, mutating: true), 'authorise the transfer out');
    }

    public function listRecords(string $zone): array
    {
        $out = [];
        for ($page = 1; $page <= 50; $page++) {
            $r = $this->get("/zones/{$zone}/records", ['per_page' => 100, 'page' => $page]);
            $this->expect($r, 'list DNS records');
            $rows = (array) $r->json('data');
            foreach ($rows as $x) {
                $out[] = ['ref' => (string) $x['id'], 'type' => (string) $x['type'], 'name' => ($x['name'] ?? '') === '' ? '@' : strtolower((string) $x['name']), 'content' => (string) $x['content'],
                    'ttl' => (int) ($x['ttl'] ?? 3600), 'priority' => isset($x['priority']) ? (int) $x['priority'] : null, 'system' => (bool) ($x['system_record'] ?? false)];
            }
            $pages = (int) ($r->json('pagination.total_pages') ?? 0);
            if (count($rows) < 100 || ($pages > 0 && $page >= $pages)) {
                break;
            }
        }

        return $out;
    }

    public function createRecord(string $zone, array $record): string
    {
        $r = $this->send('POST', "/zones/{$zone}/records", $this->recordBody($record), mutating: true);
        $this->expect($r, 'add the DNS record');

        return (string) $r->json('data.id');
    }

    public function updateRecord(string $zone, string $ref, array $record): void
    {
        $this->expect($this->send('PATCH', "/zones/{$zone}/records/{$ref}", $this->recordBody($record), mutating: true), 'update the DNS record');
    }

    public function deleteRecord(string $zone, string $ref): void
    {
        $this->expect($this->send('DELETE', "/zones/{$zone}/records/{$ref}", null, mutating: true, tolerate: [404]), 'delete the DNS record');
    }

    public function parseWebhook(array $payload): ?array
    {
        $event = $payload['name'] ?? null;
        if (! is_string($event) || $event === '') {
            return null;
        }
        $data = (array) ($payload['data'] ?? []);
        $name = $data['domain']['name'] ?? ($data['name'] ?? null);

        return ['event' => $event, 'fqdn' => is_string($name) ? strtolower($name) : null, 'id' => isset($payload['request_identifier']) ? (string) $payload['request_identifier'] : null];
    }

    /** @param array{type:string, name:string, content:string, ttl:int, priority:?int} $r @return array<string, mixed> */
    private function recordBody(array $r): array
    {
        $body = ['type' => $r['type'], 'name' => $r['name'] === '@' ? '' : $r['name'], 'content' => $r['content'], 'ttl' => $r['ttl']];
        if (in_array($r['type'], ['MX', 'SRV'], true) && $r['priority'] !== null) {
            $body['priority'] = $r['priority'];
        }

        return $body;
    }

    /** @param array<string, mixed> $query @param list<int> $tolerate */
    private function get(string $path, array $query = [], array $tolerate = []): Response
    {
        return $this->http->request('GET', "/v2/{$this->acct}{$path}", $query, null, $this->token, $tolerate);
    }

    /** @param array<array-key, mixed>|null $json @param list<int> $tolerate */
    private function send(string $method, string $path, ?array $json, bool $mutating = false, array $tolerate = []): Response
    {
        return $this->http->request($method, "/v2/{$this->acct}{$path}", [], $json ?? ($method === 'POST' || $method === 'PUT' ? [] : null), $this->token, $tolerate, $mutating);
    }

    private function id(Response $r): ?string
    {
        $id = $r->json('data.id');

        return $id !== null ? (string) $id : null;
    }

    private function expect(Response $r, string $what): void
    {
        if ($r->successful()) {
            return;
        }
        $msg = (string) ($r->json('message') ?? 'no reason given');
        if ($errors = $r->json('errors')) {
            $msg .= ' '.json_encode($errors, JSON_UNESCAPED_SLASHES);
        }
        throw RegistrarException::permanent("DNSimple could not {$what}: ".mb_substr($msg, 0, 300), $r->status());
    }
}

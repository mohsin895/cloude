<?php

declare(strict_types=1);

namespace App\Modules\Hosting\Panels;

use App\Modules\Hosting\Models\HostingServer;
use Illuminate\Http\Client\Response;

/**
 * Plesk Obsidian through its REST API v2 (https://host:8443/api/v2/...) with an API key sent as
 * X-API-Key. Customers are /clients, subscriptions are /domains (a domain with no parent is a
 * subscription), databases /databases and /dbusers, DNS /dns/records. Operations the REST resources
 * do not cover use the documented CLI bridge POST /api/v2/cli/<utility>/call with a JSON list of
 * arguments (never a shell string): subscription --webspace-off / --webspace-on /
 * --switch-subscription and ftpsubaccount --create / --remove.
 *
 * Not offered through this adapter (no documented REST resource): resource limits outside the service
 * plan, panel sign-in links, usage statistics, SSL installation and backups. capabilities() says so.
 */
final class PleskAdapter implements PanelAdapter
{
    private PanelHttp $http;

    public function __construct(private readonly HostingServer $server)
    {
        $this->http = new PanelHttp($server);
    }

    public function capabilities(): array
    {
        $on = ['provision', 'suspend', 'terminate', 'change_package', 'password', 'databases', 'ftp', 'dns', 'reseller'];

        return array_combine(self::FEATURES, array_map(fn ($f) => in_array($f, $on, true), self::FEATURES));
    }

    public function test(): array
    {
        $s = $this->json('GET', '/api/v2/server');

        return ['panel' => 'plesk', 'version' => (string) ($s['panel_version'] ?? 'unknown'), 'hostname' => $s['hostname'] ?? null, 'platform' => $s['platform'] ?? null];
    }

    public function createAccount(AccountSpec $spec): array
    {
        $client = $this->json('POST', '/api/v2/clients', [
            'name' => $spec->username, 'login' => $spec->username, 'password' => $spec->password, 'email' => $spec->email,
            'type' => $spec->reseller ? 'reseller' : 'customer',
        ] + ($spec->owner ? ['owner_login' => $spec->owner] : []));
        $clientId = (int) ($client['id'] ?? 0);
        if ($clientId <= 0) {
            throw PanelException::permanent('Plesk did not return the new customer id.');
        }
        if ($spec->reseller) {
            return ['panel_ref' => "client:{$clientId}"];
        }
        try {
            $domain = $this->json('POST', '/api/v2/domains', array_filter([
                'name' => $spec->domain, 'hosting_type' => 'virtual',
                'hosting_settings' => ['ftp_login' => $spec->username, 'ftp_password' => $spec->password],
                'owner_client' => ['login' => $spec->username], 'plan' => ['name' => $spec->package],
                'ipv4' => $spec->ip ? [$spec->ip] : null,
            ]));
        } catch (PanelException $e) {
            // Do not leave an empty customer behind: remove it, then report the original failure.
            try {
                $this->http->send('DELETE', '/api/v2/clients/'.$clientId, [], null, null, $this->auth());
            } catch (PanelException) {
            }
            throw $e;
        }

        return ['panel_ref' => "client:{$clientId};domain:".(int) ($domain['id'] ?? 0)];
    }

    public function accountInfo(AccountRef $ref): ?array
    {
        $ids = self::ids($ref);
        $res = $this->http->send('GET', isset($ids['domain']) ? '/api/v2/domains/'.$ids['domain'] : '/api/v2/clients/'.($ids['client'] ?? 0), [], null, null, $this->auth());
        if ($res->status() === 404) {
            return null;
        }
        $d = $this->decode($res);

        return ['suspended' => null, 'package' => null, 'domain' => $d['name'] ?? $ref->domain];
    }

    public function suspend(AccountRef $ref, string $reason): void
    {
        $this->cli('subscription', ['--webspace-off', $ref->domain]);
    }

    public function unsuspend(AccountRef $ref): void
    {
        $this->cli('subscription', ['--webspace-on', $ref->domain]);
    }

    public function terminate(AccountRef $ref): void
    {
        $ids = self::ids($ref);
        if (isset($ids['domain'])) {
            $this->expectOk($this->http->send('DELETE', '/api/v2/domains/'.$ids['domain'], [], null, null, $this->auth()), true);
        }
        if (isset($ids['client'])) {
            $this->expectOk($this->http->send('DELETE', '/api/v2/clients/'.$ids['client'], [], null, null, $this->auth()), true);
        }
    }

    public function changePackage(AccountRef $ref, string $package): void
    {
        $this->cli('subscription', ['--switch-subscription', $ref->domain, '-service-plan', $package]);
    }

    public function setLimits(AccountRef $ref, array $limits): void
    {
        throw PanelException::unsupported('Plesk', 'Changing limits outside the service plan');
    }

    public function setPassword(AccountRef $ref, string $password): void
    {
        $this->json('PUT', '/api/v2/clients/'.(self::ids($ref)['client'] ?? throw PanelException::permanent('The Plesk customer id is unknown.')), ['password' => $password]);
    }

    public function usage(AccountRef $ref): array
    {
        throw PanelException::unsupported('Plesk', 'Usage statistics');
    }

    public function loginUrl(AccountRef $ref): ?string
    {
        return null;
    }

    public function databasePrefix(AccountRef $ref): string
    {
        return '';
    }

    public function listDatabases(AccountRef $ref): array
    {
        $rows = $this->json('GET', '/api/v2/databases', null, ['domain' => $ref->domain]);

        return array_values(array_map(fn ($d) => ['name' => (string) ($d['name'] ?? ''), 'users' => [], 'size_mb' => null], array_is_list($rows) ? $rows : []));
    }

    public function createDatabase(AccountRef $ref, string $name, string $user, string $password): void
    {
        $servers = $this->json('GET', '/api/v2/dbservers');
        $server = collect(array_is_list($servers) ? $servers : [])->first(fn ($s) => in_array(strtolower((string) ($s['type'] ?? '')), ['mysql', 'mariadb'], true));
        if (! $server) {
            throw PanelException::config('No MySQL/MariaDB database server is registered in Plesk.');
        }
        $db = $this->json('POST', '/api/v2/databases', ['name' => $name, 'type' => 'mysql', 'parent_domain' => ['name' => $ref->domain], 'server_id' => (int) $server['id']]);
        $this->json('POST', '/api/v2/dbusers', ['login' => $user, 'password' => $password, 'database_id' => (int) ($db['id'] ?? 0)]);
    }

    public function deleteDatabase(AccountRef $ref, string $name, ?string $user): void
    {
        $rows = $this->json('GET', '/api/v2/databases', null, ['domain' => $ref->domain]);
        $db = collect(array_is_list($rows) ? $rows : [])->firstWhere('name', $name) ?? throw PanelException::permanent("Database {$name} was not found.");
        $this->expectOk($this->http->send('DELETE', '/api/v2/databases/'.(int) $db['id'], [], null, null, $this->auth()), true);
    }

    public function listFtp(AccountRef $ref): array
    {
        $rows = $this->json('GET', '/api/v2/ftpusers', null, ['domain' => $ref->domain]);

        return array_values(array_map(fn ($f) => ['login' => (string) ($f['name'] ?? ''), 'directory' => $f['home'] ?? null, 'quota_mb' => isset($f['quota']) && $f['quota'] > 0 ? (float) $f['quota'] / 1048576 : null],
            array_is_list($rows) ? $rows : []));
    }

    public function createFtp(AccountRef $ref, string $login, string $password, ?int $quotaMb, string $directory): void
    {
        $this->cli('ftpsubaccount', array_merge(['--create', $login, '-passwd', $password, '-domain', $ref->domain, '-home', $directory], $quotaMb ? ['-quota', $quotaMb.'M'] : []));
    }

    public function deleteFtp(AccountRef $ref, string $login): void
    {
        $this->cli('ftpsubaccount', ['--remove', $login, '-domain', $ref->domain]);
    }

    public function listDns(AccountRef $ref, string $domain): array
    {
        $rows = $this->json('GET', '/api/v2/dns/records', null, ['domain' => $domain]);
        $out = [];
        foreach (array_is_list($rows) ? $rows : [] as $r) {
            $type = strtoupper((string) ($r['type'] ?? ''));
            if (! in_array($type, ['A', 'AAAA', 'CNAME', 'MX', 'TXT'], true)) {
                continue;
            }
            $out[] = ['id' => (string) $r['id'], 'type' => $type, 'name' => rtrim((string) ($r['host'] ?? ''), '.'), 'value' => rtrim((string) ($r['value'] ?? ''), '.'),
                'ttl' => isset($r['ttl']) && is_numeric($r['ttl']) ? (int) $r['ttl'] : null, 'priority' => isset($r['opt']) && is_numeric($r['opt']) ? (int) $r['opt'] : null];
        }

        return $out;
    }

    public function addDnsRecord(AccountRef $ref, string $domain, array $record): void
    {
        $host = $record['name'] === '@' ? '' : $record['name'];
        $this->json('POST', '/api/v2/dns/records', array_filter(['type' => $record['type'], 'host' => $host, 'value' => $record['value'], 'ttl' => $record['ttl'],
            'opt' => $record['type'] === 'MX' ? (string) ($record['priority'] ?? 10) : null], fn ($v) => $v !== null), ['domain' => $domain]);
    }

    public function deleteDnsRecord(AccountRef $ref, string $domain, array $record): void
    {
        $this->expectOk($this->http->send('DELETE', '/api/v2/dns/records/'.rawurlencode($record['id']), [], null, null, $this->auth()), true);
    }

    public function installSsl(AccountRef $ref, string $domain, string $certificate, string $privateKey, ?string $caBundle): void
    {
        throw PanelException::unsupported('Plesk', 'Installing a certificate');
    }

    public function requestAutoSsl(AccountRef $ref): void
    {
        throw PanelException::unsupported('Plesk', 'Automatic SSL');
    }

    public function listBackups(AccountRef $ref): array
    {
        throw PanelException::unsupported('Plesk', 'Backups');
    }

    public function createBackup(AccountRef $ref): void
    {
        throw PanelException::unsupported('Plesk', 'Backups');
    }

    public function resellerAccounts(AccountRef $reseller): array
    {
        $rows = $this->json('GET', '/api/v2/clients');
        $owner = self::ids($reseller)['client'] ?? null;

        return array_values(array_map(fn ($c) => ['username' => (string) $c['login'], 'domain' => null, 'suspended' => null],
            array_filter(array_is_list($rows) ? $rows : [], fn ($c) => ($c['type'] ?? '') === 'customer' && $owner !== null && (int) ($c['owner_id'] ?? 0) === $owner)));
    }

    /** @param list<string> $params */
    private function cli(string $utility, array $params): void
    {
        $r = $this->json('POST', '/api/v2/cli/'.$utility.'/call', ['params' => $params]);
        if ((int) ($r['code'] ?? 1) !== 0) {
            $msg = trim((string) (($r['stderr'] ?? '') ?: ($r['stdout'] ?? '')));
            throw PanelException::permanent('Plesk: '.($msg !== '' ? PanelHttp::redactText($msg) : "{$utility} failed"));
        }
    }

    /**
     * @param  array<string, mixed>|null  $body
     * @param  array<string, mixed>  $query
     * @return array<array-key, mixed>
     */
    private function json(string $method, string $path, ?array $body = null, array $query = []): array
    {
        return $this->decode($this->http->send($method, $path, $query, null, $body, $this->auth()));
    }

    /** @return array<array-key, mixed> */
    private function decode(Response $res): array
    {
        $this->expectOk($res);
        $json = $res->json();

        return is_array($json) ? $json : [];
    }

    private function expectOk(Response $res, bool $allowEmpty = false): void
    {
        if ($res->successful()) {
            return;
        }
        $json = $res->json();
        $msg = is_array($json) ? (string) ($json['message'] ?? $json['errors'][0] ?? '') : '';
        if ($res->status() === 404) {
            throw PanelException::permanent('Plesk: not found'.($msg !== '' ? " ({$msg})" : '').'.', 404);
        }
        throw PanelException::permanent('Plesk: '.($msg !== '' ? $msg : 'HTTP '.$res->status()), $res->status());
    }

    /** @return array<string, string> */
    private function auth(): array
    {
        return ['X-API-Key' => $this->server->credentials];
    }

    /** "client:12;domain:34" → ['client' => 12, 'domain' => 34]. @return array<string, int> */
    private static function ids(AccountRef $ref): array
    {
        $out = [];
        foreach (explode(';', (string) $ref->panelRef) as $part) {
            [$k, $v] = array_pad(explode(':', $part, 2), 2, null);
            if ($k !== null && is_numeric($v) && (int) $v > 0) {
                $out[$k] = (int) $v;
            }
        }

        return $out;
    }
}

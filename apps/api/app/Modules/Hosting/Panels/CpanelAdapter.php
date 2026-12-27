<?php

declare(strict_types=1);

namespace App\Modules\Hosting\Panels;

use App\Modules\Hosting\Models\HostingServer;

/**
 * cPanel & WHM through WHM API 1 (https://host:2087/json-api/<function>?api.version=1) authenticated
 * with an API token ("Authorization: whm <user>:<token>"). cPanel account features (databases, FTP,
 * SSL, backups) go through WHM API 1 `uapi_cpanel` with cpanel.user / cpanel.module / cpanel.function.
 * Requests are POSTed as forms so passwords never appear in URLs or the panel's access log.
 *
 * WHM API 1 reports success in metadata.result (1/0) with the reason in metadata.reason; UAPI reports
 * it in data.uapi.status with messages in data.uapi.errors.
 */
final class CpanelAdapter implements PanelAdapter
{
    private PanelHttp $http;

    public function __construct(private readonly HostingServer $server)
    {
        $this->http = new PanelHttp($server);
    }

    public function capabilities(): array
    {
        return array_fill_keys(self::FEATURES, true);
    }

    public function test(): array
    {
        $v = $this->whm('version');
        $this->whm('listpkgs'); // proves the token may read packages (needed to provision)

        return ['panel' => 'cpanel', 'version' => (string) ($v['version'] ?? 'unknown')];
    }

    public function createAccount(AccountSpec $spec): array
    {
        $params = ['username' => $spec->username, 'domain' => $spec->domain, 'plan' => $spec->package, 'contactemail' => $spec->email, 'password' => $spec->password];
        if ($spec->owner) {
            $params['owner'] = $spec->owner;
        }
        if ($spec->ip) {
            $params['ip'] = $spec->ip;
        }
        $this->whm('createacct', $params);
        if ($spec->reseller) {
            $this->whm('setupreseller', ['user' => $spec->username, 'makeowner' => 1]);
            if (isset($spec->limits['max_accounts'])) {
                $this->whm('setresellerlimits', ['user' => $spec->username, 'enable_account_limit' => 1, 'account_limit' => (int) $spec->limits['max_accounts']]);
            }
        }

        return ['panel_ref' => null];
    }

    public function accountInfo(AccountRef $ref): ?array
    {
        try {
            $d = $this->whm('accountsummary', ['user' => $ref->username]);
        } catch (PanelException $e) {
            if ($e->kind === 'permanent' && preg_match('/does not exist|no such|not exist|could not find|is not a valid/i', $e->getMessage())) {
                return null;
            }
            throw $e;
        }
        $acct = $d['acct'][0] ?? null;

        return $acct ? ['suspended' => (bool) ($acct['suspended'] ?? false), 'package' => $acct['plan'] ?? null, 'domain' => $acct['domain'] ?? null] : null;
    }

    public function suspend(AccountRef $ref, string $reason): void
    {
        $this->whm('suspendacct', ['user' => $ref->username, 'reason' => $reason]);
    }

    public function unsuspend(AccountRef $ref): void
    {
        $this->whm('unsuspendacct', ['user' => $ref->username]);
    }

    public function terminate(AccountRef $ref): void
    {
        $this->whm('removeacct', ['username' => $ref->username]);
    }

    public function changePackage(AccountRef $ref, string $package): void
    {
        $this->whm('changepackage', ['user' => $ref->username, 'pkg' => $package]);
    }

    public function setLimits(AccountRef $ref, array $limits): void
    {
        $map = ['disk_mb' => 'QUOTA', 'bandwidth_mb' => 'BWLIMIT', 'databases' => 'MAXSQL', 'ftp_accounts' => 'MAXFTP', 'email_accounts' => 'MAXPOP', 'addon_domains' => 'MAXADDON'];
        $params = ['user' => $ref->username];
        foreach ($map as $k => $p) {
            if (array_key_exists($k, $limits)) {
                $params[$p] = $limits[$k] === null ? 'unlimited' : (int) $limits[$k];
            }
        }
        $this->whm('modifyacct', $params);
    }

    public function setPassword(AccountRef $ref, string $password): void
    {
        $this->whm('passwd', ['user' => $ref->username, 'password' => $password]);
    }

    public function usage(AccountRef $ref): array
    {
        $acct = $this->whm('accountsummary', ['user' => $ref->username])['acct'][0] ?? [];
        $bw = $this->whm('showbw', ['searchtype' => 'user', 'search' => $ref->username])['acct'][0] ?? [];
        $dbs = $this->uapi($ref, 'Mysql', 'list_databases');
        $ftp = $this->uapi($ref, 'Ftp', 'list_ftp');

        return [
            'disk_mb' => self::mb($acct['diskused'] ?? null), 'disk_limit_mb' => self::mb($acct['disklimit'] ?? null),
            'bandwidth_mb' => isset($bw['totalbytes']) ? round((float) $bw['totalbytes'] / 1048576, 1) : null,
            'bandwidth_limit_mb' => isset($bw['limit']) && is_numeric($bw['limit']) && (float) $bw['limit'] > 0 ? round((float) $bw['limit'] / 1048576, 1) : null,
            'databases' => is_array($dbs) ? count($dbs) : null,
            'ftp_accounts' => is_array($ftp) ? count(array_filter($ftp, fn ($f) => ($f['type'] ?? '') === 'sub')) : null,
            'email_accounts' => null,
        ];
    }

    public function loginUrl(AccountRef $ref): ?string
    {
        $d = $this->whm('create_user_session', ['user' => $ref->username, 'service' => 'cpaneld']);

        return isset($d['url']) && is_string($d['url']) && str_starts_with($d['url'], 'https://') ? $d['url'] : null;
    }

    public function databasePrefix(AccountRef $ref): string
    {
        return substr($ref->username, 0, 16).'_';
    }

    public function listDatabases(AccountRef $ref): array
    {
        return array_values(array_map(fn ($d) => ['name' => (string) $d['database'], 'users' => array_values(array_map('strval', (array) ($d['users'] ?? []))),
            'size_mb' => isset($d['disk_usage']) ? round((float) $d['disk_usage'] / 1048576, 1) : null], (array) $this->uapi($ref, 'Mysql', 'list_databases')));
    }

    public function createDatabase(AccountRef $ref, string $name, string $user, string $password): void
    {
        $this->uapi($ref, 'Mysql', 'create_database', ['name' => $name]);
        $this->uapi($ref, 'Mysql', 'create_user', ['name' => $user, 'password' => $password]);
        $this->uapi($ref, 'Mysql', 'set_privileges_on_database', ['user' => $user, 'database' => $name, 'privileges' => 'ALL PRIVILEGES']);
    }

    public function deleteDatabase(AccountRef $ref, string $name, ?string $user): void
    {
        $this->uapi($ref, 'Mysql', 'delete_database', ['name' => $name]);
        if ($user) {
            $this->uapi($ref, 'Mysql', 'delete_user', ['name' => $user]);
        }
    }

    public function listFtp(AccountRef $ref): array
    {
        $rows = array_filter((array) $this->uapi($ref, 'Ftp', 'list_ftp'), fn ($f) => ($f['type'] ?? 'sub') === 'sub');

        return array_values(array_map(fn ($f) => ['login' => (string) $f['user'], 'directory' => $f['homedir'] ?? null, 'quota_mb' => null], $rows));
    }

    public function createFtp(AccountRef $ref, string $login, string $password, ?int $quotaMb, string $directory): void
    {
        $this->uapi($ref, 'Ftp', 'add_ftp', ['user' => $login, 'pass' => $password, 'quota' => $quotaMb ?? 0, 'homedir' => $directory]);
    }

    public function deleteFtp(AccountRef $ref, string $login): void
    {
        $this->uapi($ref, 'Ftp', 'delete_ftp', ['user' => $login, 'destroy' => 0]);
    }

    public function listDns(AccountRef $ref, string $domain): array
    {
        $records = $this->whm('dumpzone', ['domain' => $domain])['zone'][0]['record'] ?? [];
        $out = [];
        foreach ($records as $r) {
            $type = (string) ($r['type'] ?? '');
            if (! in_array($type, ['A', 'AAAA', 'CNAME', 'MX', 'TXT'], true)) {
                continue;
            }
            $out[] = ['id' => (string) ($r['Line'] ?? ''), 'type' => $type, 'name' => rtrim((string) ($r['name'] ?? ''), '.'),
                'value' => (string) ($r['address'] ?? $r['cname'] ?? $r['exchange'] ?? $r['txtdata'] ?? ''), 'ttl' => isset($r['ttl']) ? (int) $r['ttl'] : null,
                'priority' => isset($r['preference']) ? (int) $r['preference'] : null];
        }

        return $out;
    }

    public function addDnsRecord(AccountRef $ref, string $domain, array $record): void
    {
        $params = ['domain' => $domain, 'name' => self::fqdn($record['name'], $domain), 'class' => 'IN', 'ttl' => $record['ttl'], 'type' => $record['type']];
        $params += match ($record['type']) {
            'A', 'AAAA' => ['address' => $record['value']],
            'CNAME' => ['cname' => $record['value']],
            'MX' => ['exchange' => $record['value'], 'preference' => $record['priority'] ?? 10],
            'TXT' => ['txtdata' => $record['value']],
            default => throw PanelException::permanent('Unsupported record type.'),
        };
        $this->whm('addzonerecord', $params);
    }

    public function deleteDnsRecord(AccountRef $ref, string $domain, array $record): void
    {
        $this->whm('removezonerecord', ['zone' => $domain, 'line' => (int) $record['id']]);
    }

    public function installSsl(AccountRef $ref, string $domain, string $certificate, string $privateKey, ?string $caBundle): void
    {
        $this->uapi($ref, 'SSL', 'install_ssl', array_filter(['domain' => $domain, 'cert' => $certificate, 'key' => $privateKey, 'cabundle' => $caBundle]));
    }

    public function requestAutoSsl(AccountRef $ref): void
    {
        $this->whm('start_autossl_check_for_one_user', ['username' => $ref->username]);
    }

    public function listBackups(AccountRef $ref): array
    {
        return array_values(array_map(fn ($b) => ['name' => (string) ($b['file'] ?? $b['name'] ?? ''), 'created_at' => isset($b['mtime']) ? date('c', (int) $b['mtime']) : null,
            'size_mb' => isset($b['size']) ? round((float) $b['size'] / 1048576, 1) : null, 'status' => $b['status'] ?? null], (array) $this->uapi($ref, 'Backup', 'list_backups')));
    }

    public function createBackup(AccountRef $ref): void
    {
        $this->uapi($ref, 'Backup', 'fullbackup_to_homedir');
    }

    public function resellerAccounts(AccountRef $reseller): array
    {
        $accts = $this->whm('listaccts', ['searchtype' => 'owner', 'search' => '^'.preg_quote($reseller->username, '/').'$'])['acct'] ?? [];

        return array_values(array_map(fn ($a) => ['username' => (string) $a['user'], 'domain' => $a['domain'] ?? null, 'suspended' => (bool) ($a['suspended'] ?? false)],
            array_filter($accts, fn ($a) => ($a['user'] ?? null) !== $reseller->username)));
    }

    /** @param array<string, mixed> $params  @return array<string, mixed> */
    private function whm(string $function, array $params = []): array
    {
        $res = $this->http->send('POST', '/json-api/'.$function, ['api.version' => 1], $params, null, $this->auth());
        $json = $res->json();
        if (! is_array($json) || ! isset($json['metadata'])) {
            throw PanelException::transient("WHM API returned an unexpected response to {$function}.");
        }
        if ((int) ($json['metadata']['result'] ?? 0) !== 1) {
            throw PanelException::permanent('cPanel: '.trim((string) ($json['metadata']['reason'] ?? "{$function} failed")));
        }

        return is_array($json['data'] ?? null) ? $json['data'] : [];
    }

    /** @param array<string, mixed> $params */
    private function uapi(AccountRef $ref, string $module, string $function, array $params = []): mixed
    {
        $res = $this->http->send('POST', '/json-api/uapi_cpanel', ['api.version' => 1],
            ['cpanel.user' => $ref->username, 'cpanel.module' => $module, 'cpanel.function' => $function] + $params, null, $this->auth());
        $json = $res->json();
        if (! is_array($json) || ! isset($json['metadata'])) {
            throw PanelException::transient("WHM API returned an unexpected response to {$module}::{$function}.");
        }
        if ((int) ($json['metadata']['result'] ?? 0) !== 1) {
            throw PanelException::permanent('cPanel: '.trim((string) ($json['metadata']['reason'] ?? 'request failed')));
        }
        $u = $json['data']['uapi'] ?? null;
        if (! is_array($u) || (int) ($u['status'] ?? 0) !== 1) {
            $errors = is_array($u['errors'] ?? null) ? implode(' ', array_map('strval', $u['errors'])) : '';
            throw PanelException::permanent('cPanel: '.($errors !== '' ? $errors : "{$module}::{$function} failed"));
        }

        return $u['data'] ?? null;
    }

    /** @return array<string, string> */
    private function auth(): array
    {
        return ['Authorization' => 'whm '.$this->server->username.':'.$this->server->credentials];
    }

    /** "1024M", "5G", "unlimited" → MB (null = unlimited/unknown). */
    private static function mb(mixed $v): ?float
    {
        if (! is_string($v) && ! is_numeric($v)) {
            return null;
        }
        if (! preg_match('/^\s*([\d.]+)\s*([KMGT]?)/i', (string) $v, $m)) {
            return null;
        }

        return round((float) $m[1] * match (strtoupper($m[2])) {
            'K' => 1 / 1024, 'G' => 1024, 'T' => 1048576, default => 1
        }, 1);
    }

    private static function fqdn(string $name, string $domain): string
    {
        return $name === '@' || $name === '' ? $domain.'.' : (str_ends_with($name, '.') ? $name : $name.'.'.$domain.'.');
    }
}

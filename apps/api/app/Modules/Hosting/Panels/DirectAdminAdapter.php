<?php

declare(strict_types=1);

namespace App\Modules\Hosting\Panels;

use App\Modules\Hosting\Models\HostingServer;

/**
 * DirectAdmin through its documented CMD_API_* commands (https://host:2222/CMD_API_...), HTTP Basic
 * authentication with an admin (or reseller) login and a login key. Account features owned by a user
 * (databases, FTP, DNS) are called as that user with DirectAdmin's "login-as" form of the username:
 * "<admin>|<user>". Responses are URL-encoded: error=0|1&text=...&details=..., or key/value maps and
 * list[] arrays for reads.
 *
 * CMD_API_SELECT_USERS toggles suspension, so suspend/unsuspend read the current state first and only
 * act when it differs; the result is read back to confirm.
 *
 * Not offered through this adapter: panel sign-in links, SSL installation, automatic SSL and backups.
 */
final class DirectAdminAdapter implements PanelAdapter
{
    private PanelHttp $http;

    public function __construct(private readonly HostingServer $server)
    {
        $this->http = new PanelHttp($server);
    }

    public function capabilities(): array
    {
        $off = ['sso', 'ssl_install', 'autossl', 'backups'];

        return array_combine(self::FEATURES, array_map(fn ($f) => ! in_array($f, $off, true), self::FEATURES));
    }

    public function test(): array
    {
        $this->call('GET', 'CMD_API_LOGIN_TEST');
        $users = $this->call('GET', 'CMD_API_SHOW_USERS', [], false);

        return ['panel' => 'directadmin', 'version' => 'unknown', 'users_listed' => count((array) ($users['list'] ?? []))];
    }

    public function createAccount(AccountSpec $spec): array
    {
        $form = ['action' => 'create', 'add' => 'Submit', 'username' => $spec->username, 'email' => $spec->email, 'passwd' => $spec->password, 'passwd2' => $spec->password,
            'domain' => $spec->domain, 'package' => $spec->package, 'notify' => 'no', 'ip' => $spec->ip ?? ($spec->reseller ? 'shared' : ($this->server->shared_ip ?? ''))];
        $this->call('POST', $spec->reseller ? 'CMD_API_ACCOUNT_RESELLER' : 'CMD_API_ACCOUNT_USER', $form, true, $spec->owner);

        return ['panel_ref' => null];
    }

    public function accountInfo(AccountRef $ref): ?array
    {
        try {
            $c = $this->call('GET', 'CMD_API_SHOW_USER_CONFIG', ['user' => $ref->username], false);
        } catch (PanelException $e) {
            if ($e->kind === 'permanent') {
                return null;
            }
            throw $e;
        }
        if (($c['error'] ?? '0') === '1' || ! isset($c['username']) && ! isset($c['domain']) && ! isset($c['suspended'])) {
            return null;
        }

        return ['suspended' => ($c['suspended'] ?? 'no') === 'yes', 'package' => $c['package'] ?? null, 'domain' => $c['domain'] ?? null];
    }

    public function suspend(AccountRef $ref, string $reason): void
    {
        $this->setSuspended($ref, true);
    }

    public function unsuspend(AccountRef $ref): void
    {
        $this->setSuspended($ref, false);
    }

    public function terminate(AccountRef $ref): void
    {
        $this->call('POST', 'CMD_API_SELECT_USERS', ['confirmed' => 'Confirm', 'delete' => 'yes', 'select0' => $ref->username]);
    }

    public function changePackage(AccountRef $ref, string $package): void
    {
        $this->call('POST', 'CMD_API_MODIFY_USER', ['action' => 'package', 'user' => $ref->username, 'package' => $package]);
    }

    public function setLimits(AccountRef $ref, array $limits): void
    {
        $map = ['disk_mb' => 'quota', 'bandwidth_mb' => 'bandwidth', 'databases' => 'mysql', 'ftp_accounts' => 'ftp', 'email_accounts' => 'nemails', 'addon_domains' => 'vdomains'];
        $form = ['action' => 'customize', 'user' => $ref->username];
        foreach ($map as $k => $f) {
            if (array_key_exists($k, $limits)) {
                if ($limits[$k] === null) {
                    $form['u'.$f] = 'ON';
                } else {
                    $form[$f] = (int) $limits[$k];
                }
            }
        }
        $this->call('POST', 'CMD_API_MODIFY_USER', $form);
    }

    public function setPassword(AccountRef $ref, string $password): void
    {
        $this->call('POST', 'CMD_API_USER_PASSWD', ['username' => $ref->username, 'passwd' => $password, 'passwd2' => $password]);
    }

    public function usage(AccountRef $ref): array
    {
        $u = $this->call('GET', 'CMD_API_SHOW_USER_USAGE', ['user' => $ref->username], false);
        $c = $this->call('GET', 'CMD_API_SHOW_USER_CONFIG', ['user' => $ref->username], false);
        $num = fn ($v) => is_numeric($v) ? (float) $v : null;

        return [
            'disk_mb' => $num($u['quota'] ?? null), 'disk_limit_mb' => $num($c['quota'] ?? null),
            'bandwidth_mb' => $num($u['bandwidth'] ?? null), 'bandwidth_limit_mb' => $num($c['bandwidth'] ?? null),
            'databases' => isset($u['mysql']) && is_numeric($u['mysql']) ? (int) $u['mysql'] : null,
            'ftp_accounts' => isset($u['ftp']) && is_numeric($u['ftp']) ? (int) $u['ftp'] : null,
            'email_accounts' => isset($u['nemails']) && is_numeric($u['nemails']) ? (int) $u['nemails'] : null,
        ];
    }

    public function loginUrl(AccountRef $ref): ?string
    {
        return null;
    }

    public function databasePrefix(AccountRef $ref): string
    {
        return $ref->username.'_';
    }

    public function listDatabases(AccountRef $ref): array
    {
        $r = $this->call('GET', 'CMD_API_DATABASES', [], false, $ref->username);

        return array_values(array_map(fn ($n) => ['name' => (string) $n, 'users' => [], 'size_mb' => null], (array) ($r['list'] ?? [])));
    }

    public function createDatabase(AccountRef $ref, string $name, string $user, string $password): void
    {
        $prefix = $this->databasePrefix($ref);
        // DirectAdmin adds the "<user>_" prefix itself.
        $this->call('POST', 'CMD_API_DATABASES', ['action' => 'create', 'name' => self::unprefix($name, $prefix), 'user' => self::unprefix($user, $prefix),
            'passwd' => $password, 'passwd2' => $password], true, $ref->username);
    }

    public function deleteDatabase(AccountRef $ref, string $name, ?string $user): void
    {
        $this->call('POST', 'CMD_API_DATABASES', ['action' => 'delete', 'select0' => $name], true, $ref->username);
    }

    public function listFtp(AccountRef $ref): array
    {
        $r = $this->call('GET', 'CMD_API_FTP', ['domain' => $ref->domain], false, $ref->username);
        $out = [];
        foreach ($r as $login => $path) {
            if (! in_array($login, ['error', 'text', 'details'], true) && is_string($path)) {
                $out[] = ['login' => (string) $login, 'directory' => $path, 'quota_mb' => null];
            }
        }

        return $out;
    }

    public function createFtp(AccountRef $ref, string $login, string $password, ?int $quotaMb, string $directory): void
    {
        $this->call('POST', 'CMD_API_FTP', ['action' => 'create', 'domain' => $ref->domain, 'user' => $login, 'type' => 'custom', 'custom_val' => $directory,
            'passwd' => $password, 'passwd2' => $password], true, $ref->username);
    }

    public function deleteFtp(AccountRef $ref, string $login): void
    {
        $this->call('POST', 'CMD_API_FTP', ['action' => 'delete', 'domain' => $ref->domain, 'select0' => explode('@', $login)[0]], true, $ref->username);
    }

    public function listDns(AccountRef $ref, string $domain): array
    {
        $res = $this->http->send('GET', '/CMD_API_DNS_CONTROL', ['domain' => $domain], null, null, $this->auth($ref->username));
        if (str_starts_with(trim($res->body()), 'error=1')) {
            $this->parse($res->body(), true);
        }
        $out = [];
        foreach (preg_split('/\R/', $res->body()) ?: [] as $line) {
            if (! preg_match('/^(\S+)\s+(?:(\d+)\s+)?IN\s+(A|AAAA|CNAME|MX|TXT)\s+(.+)$/', trim($line), $m)) {
                continue;
            }
            $priority = null;
            $value = trim($m[4]);
            if ($m[3] === 'MX' && preg_match('/^(\d+)\s+(\S+)$/', $value, $mx)) {
                [$priority, $value] = [(int) $mx[1], $mx[2]];
            }
            $value = trim(rtrim($value, '.'), '"');
            $name = rtrim($m[1], '.');
            $out[] = ['id' => base64_encode($m[3]."\n".$m[1]."\n".trim($m[4])), 'type' => $m[3], 'name' => $name === $domain ? '@' : $name, 'value' => $value,
                'ttl' => $m[2] !== '' ? (int) $m[2] : null, 'priority' => $priority];
        }

        return $out;
    }

    public function addDnsRecord(AccountRef $ref, string $domain, array $record): void
    {
        $value = $record['type'] === 'MX' ? $record['value'].'.' : (in_array($record['type'], ['CNAME'], true) && ! str_ends_with($record['value'], '.') ? $record['value'].'.' : $record['value']);
        $form = ['domain' => $domain, 'action' => 'add', 'type' => $record['type'], 'name' => $record['name'] === '@' ? $domain.'.' : $record['name'], 'value' => $value,
            'ttl' => $record['ttl']];
        if ($record['type'] === 'MX') {
            $form['value'] = (string) ($record['priority'] ?? 10);
            $form['mx_value'] = $value;
        }
        $this->call('POST', 'CMD_API_DNS_CONTROL', $form, true, $ref->username);
    }

    public function deleteDnsRecord(AccountRef $ref, string $domain, array $record): void
    {
        [$type, $name, $value] = array_pad(explode("\n", (string) base64_decode($record['id'], true)), 3, '');
        if ($type === '' || $name === '') {
            throw PanelException::permanent('That record could not be identified. Reload the zone and try again.');
        }
        $key = strtolower($type === 'AAAA' ? 'aaaa' : $type).'recs0';
        $this->call('POST', 'CMD_API_DNS_CONTROL', ['domain' => $domain, 'action' => 'select', 'delete' => 'Delete Selected',
            $key => http_build_query(['name' => $name, 'value' => $value])], true, $ref->username);
    }

    public function installSsl(AccountRef $ref, string $domain, string $certificate, string $privateKey, ?string $caBundle): void
    {
        throw PanelException::unsupported('DirectAdmin', 'Installing a certificate');
    }

    public function requestAutoSsl(AccountRef $ref): void
    {
        throw PanelException::unsupported('DirectAdmin', 'Automatic SSL');
    }

    public function listBackups(AccountRef $ref): array
    {
        throw PanelException::unsupported('DirectAdmin', 'Backups');
    }

    public function createBackup(AccountRef $ref): void
    {
        throw PanelException::unsupported('DirectAdmin', 'Backups');
    }

    public function resellerAccounts(AccountRef $reseller): array
    {
        $r = $this->call('GET', 'CMD_API_SHOW_USERS', ['reseller' => $reseller->username], false);

        return array_values(array_map(fn ($u) => ['username' => (string) $u, 'domain' => null, 'suspended' => null], (array) ($r['list'] ?? [])));
    }

    private function setSuspended(AccountRef $ref, bool $suspend): void
    {
        $info = $this->accountInfo($ref) ?? throw PanelException::permanent("DirectAdmin has no user {$ref->username}.");
        if ($info['suspended'] === $suspend) {
            return; // already in the wanted state: the select command would toggle it back
        }
        $this->call('POST', 'CMD_API_SELECT_USERS', ['location' => 'CMD_SELECT_USERS', 'suspend' => $suspend ? 'Suspend' : 'Unsuspend', 'select0' => $ref->username]);
        $after = $this->accountInfo($ref);
        if (($after['suspended'] ?? null) !== $suspend) {
            throw PanelException::transient('DirectAdmin did not confirm the '.($suspend ? 'suspension' : 'unsuspension').'.');
        }
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function call(string $method, string $command, array $params = [], bool $requireOk = true, ?string $asUser = null): array
    {
        $res = $method === 'GET'
            ? $this->http->send('GET', '/'.$command, $params, null, null, $this->auth($asUser))
            : $this->http->send('POST', '/'.$command, [], $params, null, $this->auth($asUser), true);
        // Some commands (CMD_API_SELECT_USERS, CMD_API_MODIFY_USER) answer success with a Location redirect.
        if ($res->status() >= 300 && $res->status() < 400) {
            $location = (string) $res->header('Location');
            if ($location === '' || stripos($location, 'LOGIN') !== false) {
                throw PanelException::config('DirectAdmin redirected to its login page. Check the login key.');
            }

            return ['error' => '0', 'redirect' => $location];
        }

        return $this->parse($res->body(), $requireOk || str_starts_with(ltrim($res->body()), 'error=1'));
    }

    /** @return array<string, mixed> */
    private function parse(string $body, bool $requireOk): array
    {
        $trim = trim($body);
        if ($trim !== '' && ($trim[0] === '<' || stripos($trim, '<html') !== false)) {
            throw PanelException::config('DirectAdmin returned a web page instead of an API response. Check the port, the login key and that the command is allowed for it.');
        }
        parse_str(html_entity_decode($trim), $out);
        /** @var array<string, mixed> $out */
        if ($requireOk && ($out['error'] ?? '1') !== '0') {
            throw PanelException::permanent('DirectAdmin: '.trim(((string) ($out['text'] ?? 'request failed')).' '.((string) ($out['details'] ?? ''))));
        }

        return $out;
    }

    /** @return array<string, string> */
    private function auth(?string $asUser = null): array
    {
        $login = $this->server->username.($asUser ? '|'.$asUser : '');

        return ['Authorization' => 'Basic '.base64_encode($login.':'.$this->server->credentials)];
    }

    private static function unprefix(string $name, string $prefix): string
    {
        return str_starts_with($name, $prefix) ? substr($name, strlen($prefix)) : $name;
    }
}

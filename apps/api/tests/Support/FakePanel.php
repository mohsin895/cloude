<?php

declare(strict_types=1);

use App\Modules\Hosting\Panels\AccountRef;
use App\Modules\Hosting\Panels\AccountSpec;
use App\Modules\Hosting\Panels\PanelAdapter;
use App\Modules\Hosting\Panels\PanelException;

/**
 * An in-memory control panel for orchestration tests. It behaves like a panel: accounts exist only
 * after createAccount, suspension is a state, and failures are injected per method.
 */
final class FakePanel implements PanelAdapter
{
    /** @var array<string, array{domain: string, package: string, suspended: bool, owner: ?string, reseller: bool}> */
    public array $accounts = [];

    /** @var array<string, list<string>> */
    public array $databases = [];

    /** @var array<string, list<string>> */
    public array $ftp = [];

    /** @var array<string, list<array<string, mixed>>> */
    public array $dns = [];

    /** @var array<string, PanelException|int> method → exception to throw (int = throw for the next N calls) */
    public array $fail = [];

    /** @var array<string, int> */
    private array $remaining = [];

    /** @var list<string> */
    public array $calls = [];

    /** @var array<string, string> */
    public array $passwords = [];

    public bool $silentCreate = false; // panel says OK but never lists the account

    /** @param array<string, bool> $caps */
    public function __construct(public array $caps = []) {}

    public function failNext(string $method, PanelException $e, int $times = 1): void
    {
        $this->fail[$method] = $e;
        $this->remaining[$method] = $times;
    }

    private function hit(string $method): void
    {
        $this->calls[] = $method;
        if (isset($this->fail[$method]) && ($this->remaining[$method] ?? 0) > 0) {
            $this->remaining[$method]--;
            throw $this->fail[$method];
        }
    }

    public function capabilities(): array
    {
        return array_merge(array_fill_keys(self::FEATURES, true), $this->caps);
    }

    public function test(): array
    {
        $this->hit('test');

        return ['panel' => 'fake', 'version' => '1.0'];
    }

    public function createAccount(AccountSpec $spec): array
    {
        $this->hit('createAccount');
        if (isset($this->accounts[$spec->username])) {
            throw PanelException::permanent('Account exists.');
        }
        if (! $this->silentCreate) {
            $this->accounts[$spec->username] = ['domain' => $spec->domain, 'package' => $spec->package, 'suspended' => false, 'owner' => $spec->owner, 'reseller' => $spec->reseller];
        }
        $this->passwords[$spec->username] = $spec->password;

        return ['panel_ref' => 'ref-'.$spec->username];
    }

    public function accountInfo(AccountRef $ref): ?array
    {
        $this->hit('accountInfo');
        $a = $this->accounts[$ref->username] ?? null;

        return $a ? ['suspended' => $a['suspended'], 'package' => $a['package'], 'domain' => $a['domain']] : null;
    }

    public function suspend(AccountRef $ref, string $reason): void
    {
        $this->hit('suspend');
        $this->accounts[$ref->username]['suspended'] = true;
    }

    public function unsuspend(AccountRef $ref): void
    {
        $this->hit('unsuspend');
        $this->accounts[$ref->username]['suspended'] = false;
    }

    public function terminate(AccountRef $ref): void
    {
        $this->hit('terminate');
        unset($this->accounts[$ref->username]);
    }

    public function changePackage(AccountRef $ref, string $package): void
    {
        $this->hit('changePackage');
        $this->accounts[$ref->username]['package'] = $package;
    }

    public function setLimits(AccountRef $ref, array $limits): void
    {
        $this->hit('setLimits');
    }

    public function setPassword(AccountRef $ref, string $password): void
    {
        $this->hit('setPassword');
        $this->passwords[$ref->username] = $password;
    }

    public function usage(AccountRef $ref): array
    {
        $this->hit('usage');

        return ['disk_mb' => 512.0, 'disk_limit_mb' => 10240.0, 'bandwidth_mb' => 2048.0, 'bandwidth_limit_mb' => null, 'databases' => count($this->databases[$ref->username] ?? []), 'ftp_accounts' => 0, 'email_accounts' => null];
    }

    public function loginUrl(AccountRef $ref): ?string
    {
        $this->hit('loginUrl');

        return 'https://panel.example.test:2083/cpsess123/login/?session=x';
    }

    public function listDatabases(AccountRef $ref): array
    {
        $this->hit('listDatabases');

        return array_map(fn ($n) => ['name' => $n, 'users' => [$n], 'size_mb' => 1.0], $this->databases[$ref->username] ?? []);
    }

    public function createDatabase(AccountRef $ref, string $name, string $user, string $password): void
    {
        $this->hit('createDatabase');
        $this->databases[$ref->username][] = $name;
    }

    public function deleteDatabase(AccountRef $ref, string $name, ?string $user): void
    {
        $this->hit('deleteDatabase');
        $this->databases[$ref->username] = array_values(array_diff($this->databases[$ref->username] ?? [], [$name]));
    }

    public function databasePrefix(AccountRef $ref): string
    {
        return $ref->username.'_';
    }

    public function listFtp(AccountRef $ref): array
    {
        $this->hit('listFtp');

        return array_map(fn ($l) => ['login' => $l, 'directory' => 'public_html', 'quota_mb' => null], $this->ftp[$ref->username] ?? []);
    }

    public function createFtp(AccountRef $ref, string $login, string $password, ?int $quotaMb, string $directory): void
    {
        $this->hit('createFtp');
        $this->ftp[$ref->username][] = $login.'@'.$ref->domain;
    }

    public function deleteFtp(AccountRef $ref, string $login): void
    {
        $this->hit('deleteFtp');
        $this->ftp[$ref->username] = array_values(array_diff($this->ftp[$ref->username] ?? [], [$login]));
    }

    public function listDns(AccountRef $ref, string $domain): array
    {
        $this->hit('listDns');

        return $this->dns[$domain] ?? [];
    }

    public function addDnsRecord(AccountRef $ref, string $domain, array $record): void
    {
        $this->hit('addDnsRecord');
        $this->dns[$domain][] = $record + ['id' => (string) (count($this->dns[$domain] ?? []) + 1)];
    }

    public function deleteDnsRecord(AccountRef $ref, string $domain, array $record): void
    {
        $this->hit('deleteDnsRecord');
        $this->dns[$domain] = array_values(array_filter($this->dns[$domain] ?? [], fn ($r) => $r['id'] !== $record['id']));
    }

    public function installSsl(AccountRef $ref, string $domain, string $certificate, string $privateKey, ?string $caBundle): void
    {
        $this->hit('installSsl');
    }

    public function requestAutoSsl(AccountRef $ref): void
    {
        $this->hit('requestAutoSsl');
    }

    public function listBackups(AccountRef $ref): array
    {
        $this->hit('listBackups');

        return [];
    }

    public function createBackup(AccountRef $ref): void
    {
        $this->hit('createBackup');
    }

    public function resellerAccounts(AccountRef $reseller): array
    {
        $this->hit('resellerAccounts');

        return [];
    }
}

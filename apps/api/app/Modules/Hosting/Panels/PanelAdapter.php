<?php

declare(strict_types=1);

namespace App\Modules\Hosting\Panels;

/**
 * One control panel. Every method calls the panel's documented API and throws PanelException when the
 * panel does not confirm success; nothing is assumed. Features a panel adapter does not support throw
 * PanelException::unsupported and are reported by capabilities(), so callers never offer them.
 */
interface PanelAdapter
{
    public const FEATURES = ['provision', 'suspend', 'terminate', 'change_package', 'set_limits', 'password', 'sso', 'usage',
        'databases', 'ftp', 'dns', 'ssl_install', 'autossl', 'backups', 'reseller'];

    /** @return array<string, bool> feature → supported */
    public function capabilities(): array;

    /** A read-only call proving the endpoint, credentials and permissions work. @return array<string, mixed> panel facts */
    public function test(): array;

    /** @return array{panel_ref: ?string} */
    public function createAccount(AccountSpec $spec): array;

    /** The account as the panel sees it, or null if the panel has no such account. @return array{suspended: ?bool, package: ?string, domain: ?string}|null */
    public function accountInfo(AccountRef $ref): ?array;

    public function suspend(AccountRef $ref, string $reason): void;

    public function unsuspend(AccountRef $ref): void;

    public function terminate(AccountRef $ref): void;

    public function changePackage(AccountRef $ref, string $package): void;

    /** @param array<string, int|null> $limits */
    public function setLimits(AccountRef $ref, array $limits): void;

    public function setPassword(AccountRef $ref, string $password): void;

    /** @return array{disk_mb: ?float, disk_limit_mb: ?float, bandwidth_mb: ?float, bandwidth_limit_mb: ?float, databases: ?int, ftp_accounts: ?int, email_accounts: ?int} */
    public function usage(AccountRef $ref): array;

    /** A one-time sign-in link to the customer's panel, if the panel supports it. */
    public function loginUrl(AccountRef $ref): ?string;

    /** @return list<array{name: string, users: list<string>, size_mb: ?float}> */
    public function listDatabases(AccountRef $ref): array;

    /** Creates database $name with user $user (both already carry any prefix the panel requires). */
    public function createDatabase(AccountRef $ref, string $name, string $user, string $password): void;

    public function deleteDatabase(AccountRef $ref, string $name, ?string $user): void;

    /** Database and user names on this panel get this prefix (e.g. "user_"), or ''. */
    public function databasePrefix(AccountRef $ref): string;

    /** @return list<array{login: string, directory: ?string, quota_mb: ?float}> */
    public function listFtp(AccountRef $ref): array;

    public function createFtp(AccountRef $ref, string $login, string $password, ?int $quotaMb, string $directory): void;

    public function deleteFtp(AccountRef $ref, string $login): void;

    /** @return list<array{id: string, type: string, name: string, value: string, ttl: ?int, priority: ?int}> */
    public function listDns(AccountRef $ref, string $domain): array;

    /** @param array{type: string, name: string, value: string, ttl: int, priority: ?int} $record */
    public function addDnsRecord(AccountRef $ref, string $domain, array $record): void;

    /** @param array{id: string, type: string, name: string, value: string} $record */
    public function deleteDnsRecord(AccountRef $ref, string $domain, array $record): void;

    public function installSsl(AccountRef $ref, string $domain, string $certificate, string $privateKey, ?string $caBundle): void;

    public function requestAutoSsl(AccountRef $ref): void;

    /** @return list<array{name: string, created_at: ?string, size_mb: ?float, status: ?string}> */
    public function listBackups(AccountRef $ref): array;

    public function createBackup(AccountRef $ref): void;

    /** Accounts owned by a reseller account, as the panel lists them. @return list<array{username: string, domain: ?string, suspended: ?bool}> */
    public function resellerAccounts(AccountRef $reseller): array;
}

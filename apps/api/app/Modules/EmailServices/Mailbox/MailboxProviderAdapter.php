<?php

declare(strict_types=1);

namespace App\Modules\EmailServices\Mailbox;

/**
 * Customer mailbox hosting. One implementation per platform (Mailcow today). This contract is for mailboxes only: the
 * platform's own outbound email (invoices, password resets) uses TransactionalAdapter, which is a different family on purpose.
 *
 * Every method either returns what the platform reported or throws MailException. Nothing here guesses. Reads return null for
 * "no such object" so a runner can tell "gone" from "could not ask".
 */
interface MailboxProviderAdapter
{
    /** @return array<string, bool> keys: domains, mailboxes, quota, password, suspend, dkim, spam, sender_lists, migration, queue, quarantine */
    public function capabilities(): array;

    /** Checks the credentials with a read call. @return array{detail: string, version: ?string} */
    public function verify(): array;

    /** @return array{active: bool, mailboxes: int, bytes_used: int}|null */
    public function readDomain(string $domain): ?array;

    /** @param array{mailboxes: int, quota_mb: int, max_mailbox_mb: int, default_mailbox_mb: int, description?: string} $limits */
    public function createDomain(string $domain, array $limits): void;

    public function deleteDomain(string $domain): void;

    /** Existing key for the selector, or null. @return array{selector: string, public_key: string, txt: string}|null */
    public function readDkim(string $domain, string $selector): ?array;

    public function createDkim(string $domain, string $selector, int $bits): void;

    /** @return array{address: string, active: bool, quota_mb: int, used_bytes: int, messages: int, name: string}|null */
    public function readMailbox(string $address): ?array;

    /** The password is passed straight through and never logged. @param array{domain: string, local_part: string, name: string, password: string, quota_mb: int, force_password_change: bool} $spec */
    public function createMailbox(array $spec): void;

    public function setMailboxActive(string $address, bool $active): void;

    public function setPassword(string $address, string $password, bool $forceChange): void;

    public function setQuota(string $address, int $quotaMb): void;

    public function deleteMailbox(string $address): void;

    /** "tag,reject" spam scores, e.g. "6,15". */
    public function setSpamScore(string $address, string $score): void;

    /** Replaces the domain's allow ("wl") or block ("bl") sender list with exactly these entries. @param list<string> $entries */
    public function setSenderList(string $domain, string $list, array $entries): void;

    /** @return list<array{id: string, from: string, subject: string, score: float, created_at: ?string}> */
    public function quarantine(string $domain, int $limit = 50): array;

    /** @return array{total: int, deferred: int} */
    public function queue(): array;

    /** Creates an IMAP pull job into the mailbox. The source password is passed through, never stored. @param array{host: string, port: int, user: string, password: string, encryption: string, interval_minutes: int, delete_from_source: bool} $spec @return string job ref */
    public function createSyncJob(string $address, array $spec): string;

    /** @return list<array{ref: string, host: string, user: string, active: bool, running: bool, last_run: ?string, message: ?string}> */
    public function readSyncJobs(string $address): array;

    public function deleteSyncJob(string $ref): void;
}

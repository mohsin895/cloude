<?php

declare(strict_types=1);

namespace App\Modules\EmailServices\Transactional;

use App\Modules\EmailServices\Mailbox\MailException;

/**
 * The platform's own outbound email (invoices, password resets, security and quota alerts). One implementation per provider: a
 * generic authenticated SMTP relay and Postmark's HTTP API. This family never creates or reads customer mailboxes and shares no
 * code path with MailboxProviderAdapter.
 */
interface TransactionalAdapter
{
    /** @return array<string, bool> keys: send, domains, webhooks */
    public function capabilities(): array;

    /** @return array{detail: string} */
    public function verify(): array;

    /**
     * Hands the message to the provider. Returns only when the provider accepted it ("accepted" is not "delivered").
     *
     * @return array{id: ?string}
     *
     * @throws MailException transient (safe to try the next provider), permanent (this message is refused), config (this account is broken), ambiguous (may have been sent)
     */
    public function send(OutboundMail $mail): array;

    /** @return array{ref: string, dkim_host: ?string, dkim_value: ?string, return_path_host: ?string, return_path_value: ?string, dkim_verified: bool, return_path_verified: bool}|null */
    public function readSendingDomain(string $domain): ?array;

    /** @return array{ref: string, dkim_host: ?string, dkim_value: ?string, return_path_host: ?string, return_path_value: ?string, dkim_verified: bool, return_path_verified: bool} */
    public function createSendingDomain(string $domain): array;

    /** Asks the provider to re-check the DNS records now, then reads the result back. @return array{dkim_verified: bool, return_path_verified: bool} */
    public function verifySendingDomain(string $ref): array;

    /** Turns a webhook payload into a normalised event, or null if it is not one we use. @param array<array-key, mixed> $payload @return array{event: string, recipient: ?string, message_id: ?string, hard: bool, detail: ?string, id: string, occurred_at: ?string}|null */
    public function parseWebhook(array $payload): ?array;
}

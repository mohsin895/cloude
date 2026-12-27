<?php

declare(strict_types=1);

namespace App\Modules\EmailServices\Transactional;

/** One message the platform itself sends. Never a customer mailbox message. */
final class OutboundMail
{
    /** @param array<string, string> $headers */
    public function __construct(
        public readonly string $to,
        public readonly string $from,
        public readonly ?string $fromName,
        public readonly string $subject,
        public readonly ?string $text,
        public readonly ?string $html,
        public readonly ?string $replyTo = null,
        public readonly string $category = 'system',
        public readonly array $headers = [],
        public readonly ?string $organizationId = null,
    ) {}
}

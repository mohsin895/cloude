<?php

declare(strict_types=1);

namespace App\Core\Outbox;

/** Dispatched by outbox:relay for each committed domain event. */
final class OutboxEventPublished
{
    /** @param array<string, mixed> $payload */
    public function __construct(
        public readonly string $id,
        public readonly string $type,
        public readonly string $aggregateType,
        public readonly string $aggregateId,
        public readonly array $payload,
    ) {}
}

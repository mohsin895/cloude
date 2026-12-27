<?php

declare(strict_types=1);

namespace App\Core\Exceptions;

use RuntimeException;

/**
 * A deliberate, client-facing error with a stable machine code. Rendered as problem+json.
 *
 *   throw ApiException::make('payment.not_verified', 'Payment has not been verified by the gateway.', 409);
 */
class ApiException extends RuntimeException
{
    /** @param array<string, mixed> $extra */
    public function __construct(
        public readonly string $errorCode,
        string $detail,
        public readonly int $status = 400,
        public readonly array $extra = [],
        public readonly ?string $title = null,
    ) {
        parent::__construct($detail);
    }

    /** @param array<string, mixed> $extra */
    public static function make(string $code, string $detail, int $status = 400, array $extra = []): self
    {
        return new self($code, $detail, $status, $extra);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Domains\Registrar;

use RuntimeException;

/**
 * A registrar call that did not succeed.
 *  - transient: network failure, 5xx, rate limit: retried with backoff.
 *  - permanent: the registrar refused the request (validation, name taken, not transferable). Not retried.
 *  - config: credentials, permissions, TLS or an operation this adapter cannot do. Not retried; staff see it.
 *  - ambiguous: a request that may have been accepted (timeout after sending). Never re-sent: the runner reads the
 *    domain back from the registrar and decides from that, or hands the case to staff.
 */
final class RegistrarException extends RuntimeException
{
    public function __construct(string $message, public readonly string $kind = 'permanent', public readonly ?int $httpStatus = null, public readonly ?int $retryAfter = null)
    {
        parent::__construct($message);
    }

    public static function transient(string $m, ?int $status = null): self
    {
        return new self($m, 'transient', $status);
    }

    public static function permanent(string $m, ?int $status = null): self
    {
        return new self($m, 'permanent', $status);
    }

    public static function config(string $m, ?int $status = null): self
    {
        return new self($m, 'config', $status);
    }

    public static function ambiguous(string $m): self
    {
        return new self($m, 'ambiguous');
    }

    public static function rateLimited(int $seconds, string $who = 'The registrar'): self
    {
        return new self("{$who} is rate limiting requests; retrying in {$seconds}s.", 'transient', 429, max(1, $seconds));
    }

    public static function unsupported(string $registrar, string $feature): self
    {
        return new self("{$feature} is not available through the {$registrar} integration.", 'config');
    }
}

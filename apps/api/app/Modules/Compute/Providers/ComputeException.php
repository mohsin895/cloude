<?php

declare(strict_types=1);

namespace App\Modules\Compute\Providers;

use RuntimeException;

/**
 * A provider call that did not succeed.
 *  - transient: network failure, timeout, 5xx, provider rate limit: worth retrying.
 *  - permanent: the provider refused the request (validation, name taken, no such server).
 *  - config: credentials, permissions, TLS, or an operation this adapter does not support.
 *  - ambiguous: a create whose outcome is unknown (connection died after sending). Never re-sent
 *    blindly: the runner looks the server up by name first, or hands the case to staff.
 */
final class ComputeException extends RuntimeException
{
    public function __construct(string $message, public readonly string $kind = 'permanent', public readonly ?int $httpStatus = null, public readonly ?int $retryAfter = null)
    {
        parent::__construct($message);
    }

    public static function transient(string $message, ?int $status = null): self
    {
        return new self($message, 'transient', $status);
    }

    public static function permanent(string $message, ?int $status = null): self
    {
        return new self($message, 'permanent', $status);
    }

    public static function config(string $message, ?int $status = null): self
    {
        return new self($message, 'config', $status);
    }

    public static function ambiguous(string $message): self
    {
        return new self($message, 'ambiguous');
    }

    /** The provider (or our own request budget for it) says to wait. Does not use up an attempt. */
    public static function rateLimited(int $seconds, string $who = 'The provider'): self
    {
        return new self("{$who} is rate limiting requests; retrying in {$seconds}s.", 'transient', 429, max(1, $seconds));
    }

    public static function unsupported(string $provider, string $feature): self
    {
        return new self("{$feature} is not available through the {$provider} integration.", 'config');
    }
}

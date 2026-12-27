<?php

declare(strict_types=1);

namespace App\Modules\EmailServices\Mailbox;

use RuntimeException;

/**
 * A mailbox-platform or transactional-provider call that did not succeed.
 *  - transient: network failure, 5xx, rate limit: retried with backoff.
 *  - permanent: the platform refused the request (validation, password rules, limits). Not retried.
 *  - config: credentials, permissions, TLS, or something this adapter cannot do. Not retried; staff see it.
 *  - ambiguous: a change that may have been applied (timeout after sending). Never re-sent blindly: the runner reads the
 *    object back from the platform and decides from that, or hands the case to staff.
 */
final class MailException extends RuntimeException
{
    public function __construct(string $message, public readonly string $kind = 'permanent', public readonly ?int $httpStatus = null, public readonly ?int $retryAfter = null, public readonly ?string $reason = null)
    {
        parent::__construct($message);
    }

    public static function transient(string $m, ?int $status = null): self
    {
        return new self($m, 'transient', $status);
    }

    public static function permanent(string $m, ?int $status = null, ?string $reason = null): self
    {
        return new self($m, 'permanent', $status, null, $reason);
    }

    public static function config(string $m, ?int $status = null): self
    {
        return new self($m, 'config', $status);
    }

    public static function ambiguous(string $m): self
    {
        return new self($m, 'ambiguous');
    }

    public static function rateLimited(int $seconds, string $who = 'The mail platform'): self
    {
        return new self("{$who} is rate limiting requests; retrying in {$seconds}s.", 'transient', 429, max(1, $seconds));
    }

    public static function unsupported(string $platform, string $feature): self
    {
        return new self("{$feature} is not available through the {$platform} integration.", 'config');
    }
}

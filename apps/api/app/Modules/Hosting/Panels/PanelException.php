<?php

declare(strict_types=1);

namespace App\Modules\Hosting\Panels;

use RuntimeException;

/**
 * A control panel call that did not succeed.
 *  - transient: network failure, timeout, 5xx, 429: worth retrying.
 *  - permanent: the panel refused the request (validation, name taken, no such account).
 *  - config: credentials, permissions, TLS or a feature this adapter does not support; retrying will not help.
 */
final class PanelException extends RuntimeException
{
    public function __construct(string $message, public readonly string $kind = 'permanent', public readonly ?int $httpStatus = null)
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

    public static function unsupported(string $panel, string $feature): self
    {
        return new self("{$feature} is not available through the {$panel} adapter.", 'config');
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Ai\Providers;

use RuntimeException;

/** A provider failure. The code is stable and safe to show; the message never contains credentials or prompts. */
final class AiProviderException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message, public readonly bool $retryable = false)
    {
        parent::__construct($message);
    }
}

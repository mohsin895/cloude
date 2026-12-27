<?php

declare(strict_types=1);

namespace App\Modules\Compute\Providers;

/** The outcome of one step: the provider task to wait for (if any), values to carry to later steps, a one-time password, and values for the operation's result. */
final class StepResult
{
    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $result
     */
    public function __construct(public readonly ?string $task = null, public readonly array $state = [], public readonly ?string $password = null, public readonly array $result = []) {}

    /** @param array<string, mixed> $state */
    public static function done(array $state = [], array $result = []): self
    {
        return new self(null, $state, null, $result);
    }

    /** @param array<string, mixed> $state */
    public static function task(string $task, array $state = [], ?string $password = null, array $result = []): self
    {
        return new self($task, $state, $password, $result);
    }
}

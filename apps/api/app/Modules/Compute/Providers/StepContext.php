<?php

declare(strict_types=1);

namespace App\Modules\Compute\Providers;

/** What a step may use: the server, the build spec (create/reinstall), the operation's parameters, state carried between steps, and a fresh read of the server. */
final class StepContext
{
    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>|null  $info
     */
    public function __construct(public readonly ServerRef $ref, public readonly ?ServerSpec $spec, public readonly array $params, public array $state = [], public readonly ?array $info = null) {}

    public function was(string $key, mixed $default = null): mixed
    {
        return $this->state[$key] ?? $default;
    }
}

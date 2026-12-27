<?php

declare(strict_types=1);

namespace App\Modules\Ai\Tools;

use App\Modules\Ai\Services\AiContext;

/** One capability the assistant may use. A tool never receives a database handle, a shell or another user's identity from the model. */
final class AiTool
{
    /**
     * @param  list<string>  $audiences  customer, admin, infra
     * @param  array<string, mixed>  $schema  JSON schema shown to the model
     * @param  array<string, mixed>  $rules  Laravel validation rules applied to the model's arguments (the model's schema is a hint, these are the rule)
     * @param  \Closure(array<string, mixed>, AiContext): array<string, mixed>  $handler
     * @param  string|null  $permission  required permission (organisation role for customers, staff permission for staff)
     * @param  string|null  $action  for risk=proposal: the whitelisted action kind the proposal can become
     */
    public function __construct(
        public readonly string $name,
        public readonly string $description,
        public readonly array $audiences,
        public readonly array $schema,
        public readonly array $rules,
        public readonly \Closure $handler,
        public readonly ?string $permission = null,
        public readonly string $risk = 'read',
        public readonly ?string $action = null,
    ) {}

    public function allowedFor(AiContext $ctx): bool
    {
        return in_array($ctx->audience, $this->audiences, true) && ($this->permission === null || $ctx->can($this->permission));
    }
}

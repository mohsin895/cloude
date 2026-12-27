<?php

declare(strict_types=1);

namespace App\Modules\Ai\Services;

use App\Modules\Companies\Services\OrganizationContext;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Identity\Models\User;

/** Who the assistant acts for. Every tool decision is made from this object, never from anything the model says. */
final class AiContext
{
    /** @param list<string> $orgPermissions */
    private function __construct(
        public readonly string $audience,
        public readonly User|StaffUser $actor,
        public readonly ?string $organizationId,
        private readonly array $orgPermissions = [],
        public readonly ?string $ip = null,
    ) {}

    public static function customer(User $user, OrganizationContext $org, ?string $ip = null): self
    {
        return new self('customer', $user, $org->organization->id, $org->permissions, $ip);
    }

    /** @param 'admin'|'infra' $audience */
    public static function staff(StaffUser $staff, string $audience = 'admin', ?string $ip = null): self
    {
        return new self($audience, $staff, null, [], $ip);
    }

    public function isStaff(): bool
    {
        return $this->actor instanceof StaffUser;
    }

    public function actorType(): string
    {
        return $this->actor instanceof StaffUser ? 'staff' : 'user';
    }

    public function can(string $permission): bool
    {
        return $this->actor instanceof StaffUser ? $this->actor->hasPermission($permission) : in_array($permission, $this->orgPermissions, true);
    }
}

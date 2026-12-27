<?php

declare(strict_types=1);

namespace App\Modules\Companies\Services;

use App\Core\Exceptions\ApiException;
use App\Modules\Companies\Models\Organization;
use App\Modules\Companies\Models\OrganizationMember;
use Illuminate\Http\Request;

/** The organisation a request acts in, resolved by the org.member middleware. */
final class OrganizationContext
{
    /** @param list<string> $permissions */
    public function __construct(
        public readonly Organization $organization,
        public readonly OrganizationMember $membership,
        public readonly string $role,
        public readonly array $permissions,
    ) {}

    public static function of(Request $request): self
    {
        $ctx = $request->attributes->get('organization_context');
        if (! $ctx instanceof self) {
            throw new \LogicException('Route is missing the org.member middleware.');
        }

        return $ctx;
    }

    public function can(string $permission): bool
    {
        return in_array($permission, $this->permissions, true);
    }

    public function authorize(string $permission): void
    {
        if (! $this->can($permission)) {
            throw ApiException::make('organization.permission_denied', "Your role in this organisation does not allow this ({$permission}).", 403);
        }
    }
}

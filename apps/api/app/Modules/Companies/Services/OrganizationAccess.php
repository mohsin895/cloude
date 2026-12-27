<?php

declare(strict_types=1);

namespace App\Modules\Companies\Services;

use App\Modules\Companies\Models\OrganizationMember;
use App\Modules\Identity\Models\AccessToken;

/**
 * Organisation roles → permissions. Roles are fixed per organisation (owner, admin, billing, technical);
 * API tokens can be narrowed further to a subset of their creator's permissions ("scopes").
 */
final class OrganizationAccess
{
    public const PERMISSIONS = [
        'org.view' => 'View the organisation',
        'org.manage' => 'Edit organisation details',
        'org.delete' => 'Close the organisation',
        'ownership.transfer' => 'Transfer ownership',
        'members.view' => 'See team members',
        'members.manage' => 'Invite, change and remove members',
        'billing.view' => 'View invoices and payments',
        'billing.manage' => 'Pay invoices and manage payment methods',
        'services.view' => 'View services',
        'services.manage' => 'Order, change and cancel services',
        'domains.manage' => 'Manage domains and DNS',
        'ai.use' => 'Use the AI assistant',
        'support.view' => 'View support tickets',
        'support.manage' => 'Open and reply to tickets',
        'api_tokens.manage' => 'Create and revoke API tokens',
        'security.view' => 'View organisation security settings',
    ];

    public const ROLE_PERMISSIONS = [
        'owner' => '*',
        'admin' => ['org.view', 'org.manage', 'members.view', 'members.manage', 'billing.view', 'billing.manage', 'services.view',
            'services.manage', 'domains.manage', 'support.view', 'support.manage', 'api_tokens.manage', 'security.view', 'ai.use'],
        'billing' => ['org.view', 'members.view', 'billing.view', 'billing.manage', 'support.view', 'support.manage', 'ai.use'],
        'technical' => ['org.view', 'members.view', 'services.view', 'services.manage', 'domains.manage', 'support.view', 'support.manage', 'ai.use'],
    ];

    /** Roles that may be granted through invitations or role changes (ownership moves only by transfer). */
    public const ASSIGNABLE = ['admin', 'billing', 'technical'];

    /** @return list<string> */
    public static function forRole(string $role): array
    {
        $perms = self::ROLE_PERMISSIONS[$role] ?? [];

        return $perms === '*' ? array_keys(self::PERMISSIONS) : $perms;
    }

    /** @return list<string> effective permissions: role permissions, narrowed by an API token's scopes */
    public static function effective(OrganizationMember $member, ?AccessToken $token = null): array
    {
        $perms = self::forRole((string) $member->role?->slug);
        $scopes = $token instanceof AccessToken ? $token->scopes() : null;

        return array_values($scopes === null ? $perms : array_intersect($perms, $scopes));
    }

    /** Only the owner manages admins; admins manage billing and technical members. */
    public static function canManageRole(string $actorRole, string $targetRole): bool
    {
        return match ($actorRole) {
            'owner' => $targetRole !== 'owner',
            'admin' => in_array($targetRole, ['billing', 'technical'], true),
            default => false,
        };
    }
}

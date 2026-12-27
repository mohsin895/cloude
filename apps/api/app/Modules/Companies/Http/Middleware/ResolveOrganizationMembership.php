<?php

declare(strict_types=1);

namespace App\Modules\Companies\Http\Middleware;

use App\Core\Exceptions\ApiException;
use App\Modules\Companies\Models\Organization;
use App\Modules\Companies\Models\OrganizationMember;
use App\Modules\Companies\Services\OrganizationAccess;
use App\Modules\Companies\Services\OrganizationContext;
use App\Modules\Identity\Models\AccessToken;
use App\Modules\Identity\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Scoped access: resolves {organization} from the route, requires the caller to be a member, and
 * narrows permissions by role and (for API tokens) by token scopes. Non-members get 404 so that
 * organisation ids cannot be probed. A token bound to one organisation cannot act in another.
 */
final class ResolveOrganizationMembership
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $orgId = (string) $request->route('organization');
        $token = $user?->currentAccessToken();

        $notFound = ApiException::make('organization.not_found', 'Organisation not found.', 404);
        if (! $user instanceof User || ! preg_match('/^[0-9a-z]{26}$/', $orgId)) {
            throw $notFound;
        }
        if ($token instanceof AccessToken && $token->organization_id !== null && $token->organization_id !== $orgId) {
            throw ApiException::make('auth.token_scope', 'This token is limited to another organisation.', 403);
        }
        $member = OrganizationMember::query()->with('role')->where(['organization_id' => $orgId, 'user_id' => $user->id])->first() ?? throw $notFound;
        /** @var Organization $org */
        $org = Organization::query()->findOrFail($orgId);
        if ($org->status === 'closed') {
            throw $notFound;
        }

        $request->attributes->set('organization_context', new OrganizationContext(
            $org, $member, (string) $member->role?->slug, OrganizationAccess::effective($member, $token instanceof AccessToken ? $token : null),
        ));

        return $next($request);
    }
}

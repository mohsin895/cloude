<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Middleware;

use App\Core\Exceptions\ApiException;
use App\Modules\Identity\Models\StaffUser;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Route middleware `permission:<name>` for staff endpoints (RBAC through roles → permissions). */
final class RequirePermission
{
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $user = $request->user();
        if (! $user instanceof StaffUser || ! $user->hasPermission($permission)) {
            throw ApiException::make('auth.permission_denied', "Missing permission: {$permission}.", 403);
        }

        return $next($request);
    }
}

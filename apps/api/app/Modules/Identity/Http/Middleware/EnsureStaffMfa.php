<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Middleware;

use App\Core\Exceptions\ApiException;
use App\Modules\Identity\Models\StaffUser;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Blocks staff without enrolled MFA. Switchable only outside production (nelsis.security.staff_mfa_required, default on). */
final class EnsureStaffMfa
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        // In production the switch cannot turn enforcement off: a leftover STAFF_MFA_REQUIRED=false must not weaken a live system.
        $required = app()->isProduction() || config('nelsis.security.staff_mfa_required', true);
        if ($user instanceof StaffUser && $required && ! $user->hasMfaEnabled()) {
            throw ApiException::make('auth.mfa_enrollment_required', 'Staff accounts must enable two-factor authentication.', 403);
        }

        return $next($request);
    }
}

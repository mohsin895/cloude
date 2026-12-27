<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Middleware;

use App\Core\Exceptions\ApiException;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Security\Services\IpRules;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * IP restrictions for privileged access, where configured:
 *  - STAFF_ALLOWED_IPS applies to every staff endpoint, including sign-in;
 *  - a staff member's own allowed_ips list applies once they are authenticated (and at sign-in).
 */
final class RestrictStaffIps
{
    public function handle(Request $request, Closure $next): Response
    {
        $ip = $request->ip();
        if (! IpRules::allows($ip, config('nelsis.security.staff_allowed_ips', []))) {
            throw ApiException::make('auth.ip_not_allowed', 'The admin console is not available from this network.', 403);
        }
        $user = $request->user();
        if ($user instanceof StaffUser && ! IpRules::allows($ip, $user->allowed_ips ?? [])) {
            throw ApiException::make('auth.ip_not_allowed', 'Your account cannot be used from this network.', 403);
        }

        return $next($request);
    }
}

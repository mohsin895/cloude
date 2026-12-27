<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Middleware;

use App\Core\Exceptions\ApiException;
use App\Modules\Identity\Models\AccessToken;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Identity\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps customer and staff credentials apart: `actor:customer` or `actor:staff`, optionally with the
 * required token ability, e.g. `actor:staff,staff:mfa-setup`. A customer token never passes a staff route.
 */
final class EnsureActor
{
    public function handle(Request $request, Closure $next, string $type, string ...$abilities): Response
    {
        $user = $request->user();
        $class = $type === 'staff' ? StaffUser::class : User::class;
        $abilities = $abilities !== [] ? $abilities : [$type];

        if (! $user instanceof $class || ! collect($abilities)->contains(fn (string $a) => $user->tokenCan($a))) {
            throw ApiException::make('auth.forbidden', 'These credentials cannot access this endpoint.', 403);
        }

        // Keep the session's last-seen IP current (shown in session lists).
        $token = $user->currentAccessToken();
        if ($token instanceof AccessToken && $token->last_ip !== $request->ip() && $request->ip() !== null) {
            $token->forceFill(['last_ip' => $request->ip()])->saveQuietly();
        }

        return $next($request);
    }
}

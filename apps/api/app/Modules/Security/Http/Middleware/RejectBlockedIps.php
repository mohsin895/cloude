<?php

declare(strict_types=1);

namespace App\Modules\Security\Http\Middleware;

use App\Core\Exceptions\ApiException;
use App\Modules\Security\Services\IpRules;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RejectBlockedIps
{
    public function __construct(private readonly IpRules $rules) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->rules->isBlocked($request->ip())) {
            throw ApiException::make('security.ip_blocked', 'Requests from your network are temporarily blocked. Contact support if you think this is a mistake.', 403);
        }

        return $next($request);
    }
}

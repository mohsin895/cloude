<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Middleware;

use App\Core\Audit\AuditLogger;
use App\Modules\Identity\Models\StaffUser;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Staff activity log: every state-changing staff request (POST/PUT/PATCH/DELETE) is written to the
 * append-only audit log with route, status and request id. Bodies are never logged (they can hold secrets);
 * the audited models record the actual before/after values.
 */
final class RecordStaffActivity
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $user = $request->user();
        if ($user instanceof StaffUser && ! $request->isMethodSafe()) {
            $route = $request->route();
            $this->audit->record('staff.request', null, null, null, [
                'method' => $request->method(),
                'route' => $route?->getName(),
                'path' => '/'.$request->path(),
                'parameters' => $route ? array_map(fn ($v) => is_object($v) && method_exists($v, 'getKey') ? $v->getKey() : (is_scalar($v) ? $v : null), $route->parameters()) : [],
                'status' => $response->getStatusCode(),
            ], $user);
        }

        return $response;
    }
}

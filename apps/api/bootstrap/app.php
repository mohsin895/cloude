<?php

declare(strict_types=1);

use App\Core\Exceptions\ApiException;
use App\Core\Exceptions\ProblemRenderer;
use App\Core\Http\Middleware\AssignRequestId;
use App\Core\Http\Middleware\EnforceIdempotency;
use App\Core\Http\Middleware\ForceJsonResponse;
use App\Core\Http\Middleware\OriginGuard;
use App\Core\Http\Middleware\PublicCache;
use App\Core\Http\Middleware\RequireSiteKey;
use App\Core\Http\Middleware\ResolveDisplayTimezone;
use App\Core\Http\Middleware\SecurityHeaders;
use App\Core\Http\Middleware\TrustWebsiteClientContext;
use App\Core\Providers\ModuleServiceProvider;
use App\Modules\Companies\Http\Middleware\ResolveOrganizationMembership;
use App\Modules\Identity\Http\Middleware\EnsureActor;
use App\Modules\Identity\Http\Middleware\EnsureStaffMfa;
use App\Modules\Identity\Http\Middleware\RecordStaffActivity;
use App\Modules\Identity\Http\Middleware\RequirePermission;
use App\Modules\Identity\Http\Middleware\RestrictStaffIps;
use App\Modules\Integrations\Http\Middleware\ApiTokenGuard;
use App\Modules\Security\Http\Middleware\RejectBlockedIps;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;

/*
 * API-only application. There is no web.php: every HTTP route is a versioned API route registered by
 * a module (app/Modules/<Name>/Routes/api_v1.php) through ModuleServiceProvider, under /api/v1.
 * Liveness probe: GET /up (framework). Readiness probe: GET /api/v1/health (DB + Redis).
 */
return Application::configure(basePath: dirname(__DIR__))
    ->withCommands([__DIR__.'/../app/Modules/Hosting/Console', __DIR__.'/../app/Modules/Compute/Console', __DIR__.'/../app/Modules/Domains/Console', __DIR__.'/../app/Modules/EmailServices/Console', __DIR__.'/../app/Modules/Payments/Console', __DIR__.'/../app/Modules/Notifications/Console', __DIR__.'/../app/Modules/Support/Console', __DIR__.'/../app/Modules/Status/Console', __DIR__.'/../app/Modules/Management/Console', __DIR__.'/../app/Modules/Integrations/Console', __DIR__.'/../app/Modules/Marketing/Console'])
    ->withRouting(
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: fn () => ModuleServiceProvider::registerApiRoutes(),
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(AssignRequestId::class);
        $middleware->prepend(OriginGuard::class);
        $middleware->append(SecurityHeaders::class);

        $middleware->group('api', [
            ForceJsonResponse::class,
            TrustWebsiteClientContext::class,
            RejectBlockedIps::class,
            ApiTokenGuard::class,
            PublicCache::class,
            'throttle:api',
            SubstituteBindings::class,
            ResolveDisplayTimezone::class,
        ]);

        // Authorisation must run before route-model binding: otherwise "not found" is returned ahead of "forbidden", and anyone who is
        // signed in (but not allowed) can learn which identifiers exist. Execution order follows the call order below.
        foreach ([EnsureActor::class, RestrictStaffIps::class, EnsureStaffMfa::class, RecordStaffActivity::class, RequirePermission::class, ResolveOrganizationMembership::class] as $guard) {
            $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: $guard);
        }

        $middleware->alias([
            'site.key' => RequireSiteKey::class,
            'idempotent' => EnforceIdempotency::class,
            'staff.ip' => RestrictStaffIps::class,
            'staff.activity' => RecordStaffActivity::class,
            'org.member' => ResolveOrganizationMembership::class,
            'actor' => EnsureActor::class,
            'staff.mfa' => EnsureStaffMfa::class,
            'permission' => RequirePermission::class,
            'abilities' => CheckAbilities::class,
            'ability' => CheckForAnyAbility::class,
        ]);

        // No redirect-to-login for an API: unauthenticated requests get a 401 problem document.
        $middleware->redirectGuestsTo(fn () => null);
        $middleware->trustProxies(at: env('TRUSTED_PROXIES', '127.0.0.1'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => true);
        $exceptions->render(fn (Throwable $e, Request $request) => ProblemRenderer::render($e, $request));
        $exceptions->context(fn () => ['request_id' => request()?->attributes->get('request_id')]);
        $exceptions->dontReport([ApiException::class]);
    })
    ->create();

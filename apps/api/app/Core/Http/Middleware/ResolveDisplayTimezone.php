<?php

declare(strict_types=1);

namespace App\Core\Http\Middleware;

use App\Core\Support\Time\TimePresenter;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Picks the presentation timezone: X-Timezone header → user's timezone → APP_DISPLAY_TIMEZONE. */
final class ResolveDisplayTimezone
{
    public function __construct(private readonly TimePresenter $presenter) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->presenter->use((string) config('nelsis.display_timezone', 'UTC')); // reset: workers serve many requests
        $header = $request->headers->get('X-Timezone');
        if (! ($header && $this->presenter->use($header))) {
            $userZone = $request->user()?->getAttribute('timezone');
            if (is_string($userZone)) {
                $this->presenter->use($userZone);
            }
        }

        $response = $next($request);
        $response->headers->set('X-Display-Timezone', $this->presenter->timezone());

        return $response;
    }
}

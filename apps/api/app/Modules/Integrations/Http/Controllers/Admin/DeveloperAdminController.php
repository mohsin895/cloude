<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Http\Controllers\Admin;

use App\Core\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Platform-wide developer usage: who is calling the API, how much, and who is hitting limits. Aggregates only; no request data. */
final class DeveloperAdminController
{
    public function usage(Request $request): JsonResponse
    {
        $days = min(90, max(1, (int) $request->query('days', 7)));
        $q = fn () => DB::table('api_request_logs')->where('created_at', '>=', now()->subDays($days)->startOfDay());
        $daily = $q()->selectRaw("to_char(date_trunc('day', created_at), 'YYYY-MM-DD') as day, count(*) as requests, count(*) filter (where status >= 500) as errors, count(*) filter (where status = 429) as rate_limited")->groupBy('day')->orderBy('day')->get();
        $orgs = $q()->selectRaw('organization_id, count(*) as requests, count(*) filter (where status = 429) as rate_limited, count(*) filter (where status >= 500) as errors')->groupBy('organization_id')->orderByDesc('requests')->limit(10)->get();
        $names = DB::table('organizations')->whereIn('id', $orgs->pluck('organization_id'))->pluck('name', 'id');

        return ApiResponse::ok([
            'days' => $days, 'total' => (int) $daily->sum('requests'), 'errors' => (int) $daily->sum('errors'), 'rate_limited' => (int) $daily->sum('rate_limited'),
            'sandbox_requests' => $q()->where('environment', 'sandbox')->count(), 'oauth_requests' => $q()->where('kind', 'oauth')->count(),
            'daily' => $daily->map(fn ($r) => ['day' => $r->day, 'requests' => (int) $r->requests, 'errors' => (int) $r->errors, 'rate_limited' => (int) $r->rate_limited])->all(),
            'top_organizations' => $orgs->map(fn ($r) => ['organization' => $names[$r->organization_id] ?? '(unknown)', 'requests' => (int) $r->requests, 'rate_limited' => (int) $r->rate_limited, 'errors' => (int) $r->errors])->all(),
            'oauth_apps' => DB::table('oauth_clients')->whereNull('revoked_at')->count(), 'customer_webhook_endpoints' => DB::table('webhook_endpoints')->whereNotNull('organization_id')->count(),
        ]);
    }
}

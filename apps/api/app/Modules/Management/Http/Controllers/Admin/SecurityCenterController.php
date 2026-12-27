<?php

declare(strict_types=1);

namespace App\Modules\Management\Http\Controllers\Admin;

use App\Core\Http\ApiResponse;
use App\Modules\Management\Services\SettingsRegistry;
use App\Modules\Portal\Services\ListQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** The security center: one place for what needs attention, built from the security tables (events, sign-in attempts, blocks, reports). */
final class SecurityCenterController
{
    public function summary(): JsonResponse
    {
        $threshold = SettingsRegistry::int('security', 'failed_login_alert');
        $since = now()->subDay();
        $noMfa = SettingsRegistry::get('security', 'staff_without_mfa_alert') ? DB::table('staff_users')->where('status', 'active')->whereNull('mfa_enabled_at')->get(['id', 'name', DB::raw('email::text as email')]) : collect();
        $suspicious = DB::table('login_attempts')->where('attempted_at', '>=', $since)->where('succeeded', false)->groupBy('ip')->havingRaw('count(*) >= ?', [$threshold])
            ->selectRaw('host(ip) as ip, count(*) as failures, count(distinct email) as accounts, max(attempted_at) as last_at')->orderByDesc('failures')->limit(20)->get();

        return ApiResponse::ok([
            'threshold' => $threshold,
            'events_24h' => DB::table('security_events')->where('created_at', '>=', $since)->groupBy('severity')->selectRaw('severity, count(*) as n')->pluck('n', 'severity'),
            'recent_events' => DB::table('security_events')->orderByDesc('created_at')->limit(15)->get(['id', 'type', 'severity', 'actor_type', DB::raw('host(ip) as ip'), 'created_at']),
            'failed_logins_24h' => DB::table('login_attempts')->where('attempted_at', '>=', $since)->where('succeeded', false)->count(),
            'successful_logins_24h' => DB::table('login_attempts')->where('attempted_at', '>=', $since)->where('succeeded', true)->count(),
            'suspicious_ips' => $suspicious,
            'active_ip_blocks' => DB::table('ip_blocks')->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->count(),
            'open_abuse_reports' => DB::table('abuse_reports')->whereIn('status', ['received', 'investigating'])->count(),
            'staff_without_mfa' => $noMfa, 'locked_users' => DB::table('users')->where('locked_until', '>', now())->count(),
            'staff_total' => DB::table('staff_users')->where('status', 'active')->count(),
            'pending_approvals' => DB::table('approval_requests')->where('status', 'pending')->where('expires_at', '>', now())->count(),
        ]);
    }

    public function loginAttempts(Request $request): JsonResponse
    {
        $q = DB::table('login_attempts')->when($request->query('ok') !== null && $request->query('ok') !== '', fn ($w) => $w->where('succeeded', filter_var($request->query('ok'), FILTER_VALIDATE_BOOLEAN)))
            ->when(trim((string) $request->query('q')), fn ($w, $t) => $w->where(fn ($x) => $x->whereRaw('email::text ilike ?', [ListQuery::like($t)])->orWhereRaw('host(ip) ilike ?', [ListQuery::like($t)])))
            ->selectRaw('id, email::text as email, host(ip) as ip, succeeded, guard, failure_reason, attempted_at')->orderByDesc('attempted_at');
        $page = $q->paginate(ListQuery::perPage($request));

        return ApiResponse::ok($page->items(), ['pagination' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()]]);
    }
}

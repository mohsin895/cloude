<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Services;

use App\Modules\Integrations\Models\IntegrationProvider;
use Illuminate\Support\Facades\DB;

/**
 * Read-only status of providers whose credentials live in a native module. The center never copies those credentials; it only
 * shows whether the module has the provider set up and what its own health check last said.
 */
final class NativeStatus
{
    /** @return array{configured:int, enabled:int, healthy:?bool, checked_at:?string, detail:?string}|null */
    public static function for(IntegrationProvider $p): ?array
    {
        $module = $p->linked['module'] ?? null;
        if ($module === null) {
            return null;
        }
        try {
            // A savepoint: a failed query here must never poison the caller's transaction.
            return DB::transaction(fn () => match ($module) {
                'payments' => self::gateway($p->slug),
                'ai' => self::ai($p->slug),
                'hosting' => self::hosting(match ($p->slug) {
                    'cpanel-whm' => 'cpanel', default => $p->slug
                }),
                'compute' => self::compute($p->slug),
                default => null,
            });
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array{configured:int, enabled:int, healthy:?bool, checked_at:?string, detail:?string} */
    private static function gateway(string $code): array
    {
        $g = DB::table('payment_gateways')->where('code', $code)->first();

        return $g ? ['configured' => 1, 'enabled' => (int) $g->enabled, 'healthy' => $g->health_status === null ? null : $g->health_status === 'healthy', 'checked_at' => $g->health_checked_at, 'detail' => $g->test_mode ? 'Test mode' : 'Live mode'] : ['configured' => 0, 'enabled' => 0, 'healthy' => null, 'checked_at' => null, 'detail' => null];
    }

    /** @return array{configured:int, enabled:int, healthy:?bool, checked_at:?string, detail:?string} */
    private static function ai(string $slug): array
    {
        $rows = DB::table('ai_providers')->where('slug', 'like', $slug.'%')->get(['enabled', 'test_ok', 'tested_at']);

        return ['configured' => $rows->count(), 'enabled' => $rows->where('enabled', true)->count(), 'healthy' => $rows->isEmpty() ? null : $rows->every(fn ($r) => $r->test_ok === true), 'checked_at' => $rows->max('tested_at'), 'detail' => null];
    }

    /** @return array{configured:int, enabled:int, healthy:?bool, checked_at:?string, detail:?string} */
    private static function hosting(string $panel): array
    {
        $rows = DB::table('hosting_servers')->where('panel', $panel)->get(['status', 'last_check_ok', 'last_checked_at']);

        return ['configured' => $rows->count(), 'enabled' => $rows->where('status', 'active')->count(), 'healthy' => $rows->isEmpty() ? null : $rows->every(fn ($r) => $r->last_check_ok === true), 'checked_at' => $rows->max('last_checked_at'), 'detail' => null];
    }

    /** @return array{configured:int, enabled:int, healthy:?bool, checked_at:?string, detail:?string} */
    private static function compute(string $slug): array
    {
        $key = str_starts_with($slug, 'proxmox') ? 'proxmox' : (str_starts_with($slug, 'hetzner') ? 'hetzner' : $slug);
        $rows = DB::table('provider_accounts as a')->join('providers as p', 'p.id', '=', 'a.provider_id')->where('p.adapter', 'like', $key.'%')->get(['a.status', 'a.last_check_ok', 'a.last_health_at']);

        return ['configured' => $rows->count(), 'enabled' => $rows->where('status', 'active')->count(), 'healthy' => $rows->isEmpty() ? null : $rows->every(fn ($r) => $r->last_check_ok === true), 'checked_at' => $rows->max('last_health_at'), 'detail' => null];
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Security\Services;

use App\Modules\Security\Models\LoginAttempt;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Credential-stuffing and password-spraying detection by source IP. Per-account lockout is handled by
 * the login service; this catches one address trying many passwords or many accounts.
 */
final class BruteForceGuard
{
    public function __construct(private readonly IpRules $rules, private readonly SecurityLog $log) {}

    /** Call after every failed sign-in. Returns true when the IP has just been blocked. */
    public function afterFailure(Request $request): bool
    {
        $ip = $request->ip();
        $cfg = config('nelsis.security.brute_force');
        if (! $ip) {
            return false;
        }
        $recent = LoginAttempt::query()->where('ip', $ip)->where('succeeded', false)
            ->where('attempted_at', '>=', now()->subSeconds((int) $cfg['window_seconds']));
        $failures = (clone $recent)->count();
        $accounts = (clone $recent)->distinct()->count('email');

        if ($failures < (int) $cfg['max_failures'] && $accounts < (int) $cfg['max_accounts']) {
            return false;
        }
        if (! Cache::add('bruteforce:blocked:'.$ip, 1, 60)) {
            return false; // already handled in the last minute
        }
        $this->rules->block($ip.(str_contains($ip, ':') ? '/128' : '/32'),
            "Automatic: {$failures} failed sign-ins across {$accounts} accounts in ".($cfg['window_seconds'] / 60).' minutes',
            now()->addMinutes((int) $cfg['block_minutes'])->toImmutable(), automatic: true);
        $this->log->event('security.ip_auto_blocked', null, $request, 'critical', ['failures' => $failures, 'accounts' => $accounts]);

        return true;
    }
}

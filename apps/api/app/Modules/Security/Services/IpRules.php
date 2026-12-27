<?php

declare(strict_types=1);

namespace App\Modules\Security\Services;

use App\Modules\Security\Models\IpBlock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\IpUtils;

/** IP block list (PostgreSQL inet/cidr containment, cached briefly) and CIDR allowlist matching. */
final class IpRules
{
    public function isBlocked(?string $ip): bool
    {
        if ($ip === null || ! filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }
        $key = 'ipblock:'.Cache::get('ipblock:version', 0).':'.$ip;

        return Cache::remember($key, 30, fn () => DB::table('ip_blocks')
            ->whereRaw('cidr >>= ?::inet', [$ip])
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->exists());
    }

    public function block(string $cidr, string $reason, ?CarbonImmutable $until, bool $automatic = false, ?string $staffId = null): IpBlock
    {
        $block = IpBlock::query()->updateOrCreate(['cidr' => $cidr], [
            'reason' => mb_substr($reason, 0, 300), 'expires_at' => $until, 'automatic' => $automatic, 'created_by' => $staffId,
        ]);
        $this->flush();

        return $block;
    }

    public function unblock(IpBlock $block): void
    {
        $block->delete();
        $this->flush();
    }

    public function flush(): void
    {
        Cache::forever('ipblock:version', (int) Cache::get('ipblock:version', 0) + 1);
    }

    /** @param list<string> $cidrs  An empty list allows everything. */
    public static function allows(?string $ip, array $cidrs): bool
    {
        return $cidrs === [] || ($ip !== null && IpUtils::checkIp($ip, $cidrs));
    }
}

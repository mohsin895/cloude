<?php

declare(strict_types=1);

namespace App\Modules\EmailServices\Services;

use App\Modules\EmailServices\Notifications\MailboxQuotaWarning;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;

/** Turns a mailbox's real usage (as last read from the platform) into warnings at 80, 90 and 100 percent, once per threshold. */
final class QuotaMonitor
{
    public static function percent(object $box): ?int
    {
        if ($box->used_bytes === null || (int) $box->quota_mb <= 0) {
            return null;
        }

        return (int) floor(((int) $box->used_bytes) / ((int) $box->quota_mb * 1048576) * 100);
    }

    /** @return int warnings sent (0 or 1) */
    public function evaluate(object $box, object $domain): int
    {
        $pct = self::percent($box);
        if ($pct === null) {
            return 0;
        }
        $thresholds = (array) config('nelsis.email.quota_alert_thresholds', [80, 90, 100]);
        $crossed = array_filter($thresholds, fn ($t) => $pct >= $t);
        $level = $crossed === [] ? 0 : max($crossed);
        $already = (int) $box->quota_alert_pct;
        if ($level === $already) {
            return 0;
        }
        DB::table('mailboxes')->where('id', $box->id)->update(['quota_alert_pct' => $level, 'updated_at' => now()]);
        if ($level < $already || $level === 0) {
            return 0; // usage went down: re-arm, no message
        }
        $ids = DB::table('organization_members as m')->join('roles as r', 'r.id', '=', 'm.role_id')->where('m.organization_id', $domain->organization_id)->whereIn('r.slug', ['owner', 'admin', 'technical'])->pluck('m.user_id');
        $used = (int) round(((int) $box->used_bytes) / 1048576);
        foreach (User::query()->whereIn('id', $ids)->get() as $u) {
            $u->notify(new MailboxQuotaWarning($domain->id, $box->local_part.'@'.$domain->domain, $level, $used, (int) $box->quota_mb));
        }

        return $ids->isEmpty() ? 0 : 1;
    }
}

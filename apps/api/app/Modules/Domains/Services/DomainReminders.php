<?php

declare(strict_types=1);

namespace App\Modules\Domains\Services;

use App\Modules\Domains\Notifications\ExpiryReminder;
use App\Modules\Identity\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Expiry reminders at 60, 30, 14, 7 and 1 days, and once after expiry. One reminder per domain, expiry date and threshold:
 * a renewed domain gets a fresh set because its expiry date changed. Each goes to the organisation's owners and
 * administrators (billing and technical roles get it too when they hold domains.manage). Reminders are sent only for domains
 * that are not in a pending or ended state.
 */
final class DomainReminders
{
    /** @return int reminders sent */
    public function run(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        $sent = 0;
        $domains = DB::table('domains')->whereIn('status', ['active', 'expiring', 'expired'])->whereNotNull('expires_at')
            ->where('expires_at', '<=', $now->addDays(max((array) config('nelsis.domains.reminder_days', [60]))))->where('expires_at', '>=', $now->subDays(7))->get();
        foreach ($domains as $d) {
            $days = (int) floor($now->diffInDays(CarbonImmutable::parse($d->expires_at), false));
            $due = $days < 0 ? [0] : array_filter((array) config('nelsis.domains.reminder_days'), fn ($t) => $days <= $t);
            if ($due === []) {
                continue;
            }
            $threshold = $days < 0 ? 0 : min($due); // the nearest threshold already crossed
            $row = ['domain_id' => $d->id, 'expires_at' => $d->expires_at, 'days_before' => $threshold];
            if (DB::table('domain_reminders')->where($row)->exists()) {
                continue;
            }
            $id = strtolower((string) Str::ulid());
            DB::table('domain_reminders')->insert($row + ['id' => $id, 'created_at' => now(), 'updated_at' => now()]);
            $n = 0;
            foreach ($this->recipients($d->organization_id) as $user) {
                $user->notify(new ExpiryReminder($d->id, $d->fqdn, CarbonImmutable::parse($d->expires_at)->toDateString(), $days, (bool) $d->auto_renew));
                $n++;
            }
            DB::table('domain_reminders')->where('id', $id)->update(['sent_at' => $n > 0 ? now() : null, 'updated_at' => now()]);
            $sent += $n > 0 ? 1 : 0;
        }

        return $sent;
    }

    /** @return iterable<User> */
    private function recipients(string $organizationId): iterable
    {
        $ids = DB::table('organization_members as m')->join('roles as r', 'r.id', '=', 'm.role_id')->where('m.organization_id', $organizationId)
            ->whereIn('r.slug', ['owner', 'admin', 'technical'])->pluck('m.user_id');

        return User::query()->whereIn('id', $ids)->get();
    }
}

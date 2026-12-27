<?php

declare(strict_types=1);

namespace App\Modules\Status\Console;

use App\Modules\Status\Models\StatusIncident;
use App\Modules\Status\Notifications\StatusAnnouncement;
use App\Modules\Status\Services\StatusBoard;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * E-mails confirmed subscribers when a published incident first appears and again when it is resolved. Each send
 * stamps subscribers_notified_at, so a run that is repeated or overlaps with another sends nothing twice.
 */
final class AnnounceStatus extends Command
{
    protected $signature = 'nelsis:status:announce';

    protected $description = 'Notify status subscribers about newly published and newly resolved incidents';

    public function handle(): int
    {
        $sent = 0;
        $announced = 0;
        $pending = StatusIncident::query()->where('published', true)
            ->where(fn ($q) => $q->whereNull('subscribers_notified_at')->orWhere(fn ($w) => $w->whereNotNull('resolved_at')->whereNull('resolution_notified_at')))
            ->orderBy('started_at')->limit(20)->get();
        foreach ($pending as $i) {
            // The start and the resolution are each claimed atomically; whichever run wins the update sends.
            $phase = $i->subscribers_notified_at === null ? 'subscribers_notified_at' : 'resolution_notified_at';
            if ($phase === 'subscribers_notified_at' && $i->resolved_at !== null) {
                // Resolved before anyone was told: one message with the final state is enough.
                DB::table('status_incidents')->where('id', $i->id)->update(['resolution_notified_at' => now()]);
            }
            $claimed = DB::table('status_incidents')->where('id', $i->id)->whereNull($phase)->update([$phase => now()]);
            if (! $claimed) {
                continue;
            }
            $announced++;
            $latest = (string) DB::table('status_incident_updates')->where('incident_id', $i->id)->orderByDesc('created_at')->value('body');
            DB::table('status_subscribers')->whereNotNull('confirmed_at')->whereNull('unsubscribed_at')->orderBy('id')->chunkById((int) config('nelsis.status.subscriber_batch', 200), function ($subs) use ($i, $latest, &$sent) {
                foreach ($subs as $s) {
                    Notification::route('mail', $s->email)->notify(new StatusAnnouncement($i->title, str_replace('_', ' ', (string) DB::table('status_incidents')->where('id', $i->id)->value('status')), $latest, rtrim((string) config('nelsis.portal_url'), '/').'/status/unsubscribe/'.StatusBoard::unsubscribeToken($s->id)));
                    $sent++;
                }
            });
        }
        $this->info("announced {$announced} incident(s), {$sent} message(s)");

        return self::SUCCESS;
    }
}

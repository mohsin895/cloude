<?php

declare(strict_types=1);

namespace App\Modules\Support\Services;

use App\Modules\Support\Models\Ticket;

/**
 * Run every minute. Marks missed SLA targets once, escalates, and closes tickets that were resolved and
 * then went quiet. A target is missed only while the clock is running (not paused for the customer).
 */
final class SlaMonitor
{
    public function __construct(private readonly TicketService $tickets) {}

    /** @return array{first_response:int, resolution:int, auto_closed:int} */
    public function run(): array
    {
        $out = ['first_response' => 0, 'resolution' => 0, 'auto_closed' => 0];
        $open = Ticket::query()->whereIn('status', TicketService::OPEN)->where('is_spam', false)->whereNull('sla_paused_at');

        foreach ((clone $open)->whereNull('first_responded_at')->whereNull('first_response_breached_at')->where('first_response_due_at', '<', now())->get() as $t) {
            $t->forceFill(['first_response_breached_at' => now()])->save();
            $this->tickets->record($t, 'sla_first_response_breached', null, ['due_at' => $t->first_response_due_at?->toIso8601String()], false);
            $this->tickets->escalate($t, 1, null, 'First response time was missed.');
            $out['first_response']++;
        }
        foreach ((clone $open)->whereNull('resolution_breached_at')->where('resolution_due_at', '<', now())->get() as $t) {
            $t->forceFill(['resolution_breached_at' => now()])->save();
            $this->tickets->record($t, 'sla_resolution_breached', null, ['due_at' => $t->resolution_due_at?->toIso8601String()], false);
            $this->tickets->escalate($t, 2, null, 'Resolution time was missed.');
            $out['resolution']++;
        }

        $days = (int) config('nelsis.support.sla.resolved_auto_close_days');
        foreach (Ticket::query()->where('status', 'resolved')->where('resolved_at', '<', now()->subDays($days))->get() as $t) {
            if ($t->last_customer_message_at && $t->resolved_at && $t->last_customer_message_at > $t->resolved_at) {
                continue;
            }
            $this->tickets->setStatus($t, 'closed', null);
            $out['auto_closed']++;
        }

        return $out;
    }
}

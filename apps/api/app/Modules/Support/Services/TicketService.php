<?php

declare(strict_types=1);

namespace App\Modules\Support\Services;

use App\Core\Database\AuthModel;
use App\Core\Exceptions\ApiException;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Notifications\TopicMail;
use App\Modules\Notifications\Services\Notifier;
use App\Modules\Support\Models\Ticket;
use App\Modules\Support\Models\TicketEvent;
use App\Modules\Support\Models\TicketMessage;
use App\Modules\Support\Models\TicketSurvey;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * The one place that changes a ticket, so every change is recorded in the ticket history, keeps the SLA clock
 * right and notifies the right people. Controllers never write ticket columns directly.
 *
 * SLA: the clocks run from creation (24x7). They pause while the ticket waits for the customer or is on hold
 * and the paused time is added back when the customer answers.
 */
final class TicketService
{
    public const OPEN = ['open', 'awaiting_customer', 'awaiting_staff', 'on_hold'];

    private const PRIORITIES = ['low', 'normal', 'high', 'urgent'];

    public function __construct(private readonly AttachmentVault $vault) {}

    /**
     * @param  array{subject:string, message:string, department_id:string, category_id?:?string, priority?:string, service_id?:?string, channel?:string, organization_id?:?string, requester_name?:?string, requester_email?:?string, spam?:array{score:int,verdict:string,reasons:list<string>}}  $in
     * @param  list<UploadedFile>  $files
     */
    public function open(array $in, ?User $user, array $files = []): Ticket
    {
        $priority = $in['priority'] ?? 'normal';
        $sla = DB::table('sla_policies')->where('priority', $priority)->first();
        $spam = $in['spam'] ?? ['score' => 0, 'verdict' => 'ok', 'reasons' => []];
        $now = CarbonImmutable::now();

        $ticket = DB::transaction(function () use ($in, $user, $files, $priority, $sla, $spam, $now) {
            $ticket = Ticket::query()->create([
                'number' => 'T-'.now()->format('ymd').'-'.Str::upper(Str::random(5)),
                'organization_id' => $in['organization_id'] ?? null, 'opened_by' => $user?->id, 'department_id' => $in['department_id'],
                'category_id' => $in['category_id'] ?? null, 'service_id' => $in['service_id'] ?? null, 'subject' => $in['subject'],
                'status' => 'awaiting_staff', 'priority' => $priority, 'channel' => $in['channel'] ?? 'portal', 'sla_policy_id' => $sla?->id,
                'first_response_due_at' => $sla ? $now->addMinutes($sla->first_response_minutes) : null,
                'resolution_due_at' => $sla ? $now->addMinutes($sla->resolution_minutes) : null,
                'requester_name' => $user ? null : ($in['requester_name'] ?? null), 'requester_email' => $user ? null : ($in['requester_email'] ?? null),
                'spam_score' => $spam['score'], 'is_spam' => $spam['verdict'] === 'flag', 'last_customer_message_at' => $now,
            ]);
            $message = TicketMessage::query()->create([
                'ticket_id' => $ticket->id, 'author_type' => $user?->getMorphClass(), 'author_id' => $user?->id, 'body' => $in['message'], 'internal' => false,
            ]);
            if ($files) {
                $this->vault->storeMany($files, $user ?? $this->guestUploader($in), $message->id, null);
            }
            $this->record($ticket, 'created', $user, ['channel' => $ticket->channel, 'priority' => $priority, 'spam' => $spam['verdict'] === 'flag' ? $spam['reasons'] : null], true);

            return $ticket;
        });

        if ($ticket->is_spam) {
            return $ticket; // held for review: no confirmation, no staff alert
        }
        Notifier::quietly(function (Notifier $n) use ($ticket, $user) {
            $ctx = ['number' => $ticket->number, 'subject' => $ticket->subject, 'ticket_id' => $ticket->id];
            if ($user) {
                $n->send($user, 'support.ticket_created', $ctx, 'support.ticket_created:'.$ticket->id, $ticket->organization_id);
            } elseif ($ticket->requester_email) {
                $this->mailRequester($ticket, 'We received your message '.$ticket->number, "Thank you. We received your message “{$ticket->subject}” and will reply to this email address.");
            }
            $n->sendToStaff($this->departmentStaff($ticket->department_id), 'staff.ticket_new', $ctx + ['priority' => ucfirst($ticket->priority), 'department' => (string) DB::table('support_departments')->where('id', $ticket->department_id)->value('name')], 'staff.ticket_new:'.$ticket->id);
        });

        return $ticket;
    }

    /** @param list<UploadedFile> $files */
    public function reply(Ticket $ticket, AuthModel $author, string $body, bool $internal = false, array $files = []): TicketMessage
    {
        $isStaff = $author instanceof StaffUser;
        if ($internal && ! $isStaff) {
            throw ApiException::make('ticket.forbidden', 'Only staff can add internal notes.', 403);
        }
        if ($ticket->status === 'closed' && ! $isStaff) {
            throw ApiException::make('ticket.closed', 'This ticket is closed. Open a new ticket and mention its number.', 409);
        }

        $message = DB::transaction(function () use ($ticket, $author, $body, $internal, $files, $isStaff) {
            $ticket = Ticket::query()->whereKey($ticket->id)->lockForUpdate()->firstOrFail();
            $message = TicketMessage::query()->create(['ticket_id' => $ticket->id, 'author_type' => $author->getMorphClass(), 'author_id' => (string) $author->getKey(), 'body' => $body, 'internal' => $internal]);
            if ($files) {
                $this->vault->storeMany($files, $author, $message->id, null);
            }
            if ($internal) {
                $this->record($ticket, 'note_added', $author, null, false);

                return $message;
            }
            $this->record($ticket, 'replied', $author, ['from' => $isStaff ? 'staff' : 'customer', 'attachments' => count($files)], true);
            if ($isStaff) {
                $updates = ['last_staff_message_at' => now()];
                if ($ticket->first_responded_at === null) {
                    $updates['first_responded_at'] = now();
                }
                if ($ticket->assigned_to === null) {
                    $updates['assigned_to'] = $author->getKey();
                    $this->record($ticket, 'assigned', $author, ['to' => $author->getKey(), 'auto' => true], false);
                }
                $ticket->forceFill($updates)->save();
                if (in_array($ticket->status, ['open', 'awaiting_staff'], true)) {
                    $this->move($ticket, 'awaiting_customer', $author);
                }
            } else {
                $ticket->forceFill(['last_customer_message_at' => now()])->save();
                $this->move($ticket, 'awaiting_staff', $author);
            }

            return $message;
        });

        $ticket->refresh();
        Notifier::quietly(function (Notifier $n) use ($ticket, $author, $internal, $body) {
            if ($internal) {
                return;
            }
            $ctx = ['number' => $ticket->number, 'subject' => $ticket->subject, 'ticket_id' => $ticket->id];
            if ($author instanceof StaffUser) {
                if ($ticket->opened_by && ($user = User::query()->find($ticket->opened_by))) {
                    $n->send($user, 'support.ticket_reply', $ctx, 'support.ticket_reply:'.$ticket->id.':'.$ticket->last_staff_message_at?->getTimestamp(), $ticket->organization_id);
                } elseif ($ticket->requester_email) {
                    $this->mailRequester($ticket, 'Reply to your message '.$ticket->number, $body);
                }
            } elseif (! $ticket->is_spam) {
                $to = $ticket->assigned_to ? StaffUser::query()->whereKey($ticket->assigned_to)->get() : $this->departmentStaff($ticket->department_id);
                $n->sendToStaff($to, 'staff.ticket_customer_reply', $ctx, 'staff.ticket_customer_reply:'.$ticket->id.':'.$ticket->last_customer_message_at?->getTimestamp());
            }
        });

        return $message;
    }

    /** Status change by staff, or by the customer closing their own ticket. */
    public function setStatus(Ticket $ticket, string $to, ?AuthModel $actor): Ticket
    {
        if (! in_array($to, [...self::OPEN, 'resolved', 'closed'], true)) {
            throw ApiException::make('ticket.bad_status', 'Unknown status.', 422);
        }
        if ($ticket->status === $to) {
            return $ticket;
        }
        DB::transaction(function () use ($ticket, $to, $actor) {
            $ticket = Ticket::query()->whereKey($ticket->id)->lockForUpdate()->firstOrFail();
            $this->move($ticket, $to, $actor);
        });

        return $ticket->refresh();
    }

    public function assign(Ticket $ticket, ?StaffUser $to, AuthModel $actor): Ticket
    {
        if ($to && ! $to->hasPermission('support.reply')) {
            throw ApiException::make('ticket.cannot_assign', 'That person cannot handle tickets.', 422);
        }
        if ($ticket->assigned_to === ($to?->id)) {
            return $ticket;
        }
        $ticket->forceFill(['assigned_to' => $to?->id])->save();
        $this->record($ticket, 'assigned', $actor, ['to' => $to?->id, 'to_name' => $to?->name], false);
        if ($to && $to->id !== $actor->getKey()) {
            Notifier::quietly(fn (Notifier $n) => $n->send($to, 'staff.ticket_new', ['number' => $ticket->number, 'subject' => $ticket->subject, 'ticket_id' => $ticket->id, 'priority' => ucfirst($ticket->priority), 'department' => 'assigned to you'], 'staff.assigned:'.$ticket->id.':'.$to->id.':'.now()->getTimestamp()));
        }

        return $ticket;
    }

    public function setPriority(Ticket $ticket, string $priority, AuthModel $actor): Ticket
    {
        if (! in_array($priority, self::PRIORITIES, true) || $priority === $ticket->priority) {
            return $ticket;
        }
        $from = $ticket->priority;
        $sla = DB::table('sla_policies')->where('priority', $priority)->first();
        $updates = ['priority' => $priority, 'sla_policy_id' => $sla?->id];
        if ($sla) {
            if ($ticket->first_responded_at === null) {
                $updates['first_response_due_at'] = $ticket->created_at->addMinutes($sla->first_response_minutes);
            }
            if (! in_array($ticket->status, ['resolved', 'closed'], true)) {
                $updates['resolution_due_at'] = $ticket->created_at->addMinutes($sla->resolution_minutes);
            }
        }
        $ticket->forceFill($updates)->save();
        $this->record($ticket, 'priority_changed', $actor, ['from' => $from, 'to' => $priority], true);

        return $ticket;
    }

    public function moveDepartment(Ticket $ticket, string $departmentId, ?string $categoryId, AuthModel $actor): Ticket
    {
        if ($ticket->department_id === $departmentId) {
            return $ticket;
        }
        $from = DB::table('support_departments')->where('id', $ticket->department_id)->value('name');
        $ticket->forceFill(['department_id' => $departmentId, 'category_id' => $categoryId, 'assigned_to' => null])->save();
        $this->record($ticket, 'department_changed', $actor, ['from' => $from, 'to' => DB::table('support_departments')->where('id', $departmentId)->value('name')], true);

        return $ticket;
    }

    public function setCategory(Ticket $ticket, ?string $categoryId, AuthModel $actor): void
    {
        if ($ticket->category_id !== $categoryId) {
            $ticket->forceFill(['category_id' => $categoryId])->save();
            $this->record($ticket, 'category_changed', $actor, ['to' => $categoryId ? DB::table('support_categories')->where('id', $categoryId)->value('name') : null], false);
        }
    }

    /** Level 1: first-response SLA missed. 2: resolution missed (priority raised to at least high). 3: manual, urgent. */
    public function escalate(Ticket $ticket, int $level, ?AuthModel $actor, string $reason): Ticket
    {
        $level = max(1, min(3, $level));
        if ($level <= $ticket->escalation_level) {
            if ($actor === null) {
                return $ticket; // automatic escalation never repeats or lowers
            }
            throw ApiException::make('ticket.already_escalated', 'This ticket is already escalated to level '.$ticket->escalation_level.' or higher.', 409);
        }
        $updates = ['escalation_level' => max($level, $ticket->escalation_level), 'escalated_at' => now()];
        $floor = $level >= 3 ? 'urgent' : ($level === 2 ? 'high' : null);
        if ($floor && array_search($ticket->priority, self::PRIORITIES, true) < array_search($floor, self::PRIORITIES, true)) {
            $updates['priority'] = $floor;
        }
        $ticket->forceFill($updates)->save();
        $this->record($ticket, 'escalated', $actor, ['level' => $level, 'reason' => $reason, 'priority' => $ticket->priority], false);

        Notifier::quietly(function (Notifier $n) use ($ticket, $level, $reason) {
            $n->sendToStaff($this->leads($ticket->department_id), 'staff.ticket_escalated', ['number' => $ticket->number, 'subject' => $ticket->subject, 'ticket_id' => $ticket->id, 'level' => $level, 'reason' => $reason], 'staff.ticket_escalated:'.$ticket->id.':'.$level);
        });

        return $ticket;
    }

    // ---- surveys ---------------------------------------------------------------------------------

    /** @return array{id:string, rating:?int, expired:bool, ticket:string}|null */
    public function surveyByToken(string $token): ?array
    {
        $s = TicketSurvey::query()->where('token_hash', hash('sha256', $token))->first();

        return $s ? ['id' => $s->id, 'rating' => $s->rating, 'expired' => $s->expires_at->isPast(), 'ticket' => (string) DB::table('tickets')->where('id', $s->ticket_id)->value('number')] : null;
    }

    public function submitSurvey(TicketSurvey $survey, int $rating, ?string $comment): void
    {
        if ($survey->submitted_at) {
            throw ApiException::make('survey.done', 'Thank you, your feedback was already received.', 409);
        }
        if ($survey->expires_at->isPast()) {
            throw ApiException::make('survey.expired', 'This survey link has expired.', 410);
        }
        $survey->forceFill(['rating' => $rating, 'comment' => $comment ? mb_substr(strip_tags($comment), 0, 2000) : null, 'submitted_at' => now()])->save();
        $ticket = Ticket::query()->find($survey->ticket_id);
        if ($ticket) {
            $this->record($ticket, 'survey_submitted', null, ['rating' => $rating], false);
        }
    }

    // ---- internals -------------------------------------------------------------------------------

    /** Applies a status change with its side effects. Call inside the ticket's transaction. */
    private function move(Ticket $ticket, string $to, ?AuthModel $actor): void
    {
        $from = $ticket->status;
        $u = ['status' => $to];
        $waiting = in_array($to, ['awaiting_customer', 'on_hold'], true);
        if ($waiting && ! $ticket->sla_paused_at) {
            $u['sla_paused_at'] = now();
        }
        if (! $waiting && $ticket->sla_paused_at) {
            $paused = (int) $ticket->sla_paused_at->diffInSeconds(now());
            if ($ticket->first_responded_at === null && $ticket->first_response_due_at) {
                $u['first_response_due_at'] = $ticket->first_response_due_at->addSeconds($paused);
            }
            if (! in_array($to, ['resolved', 'closed'], true) && $ticket->resolution_due_at) {
                $u['resolution_due_at'] = $ticket->resolution_due_at->addSeconds($paused);
            }
            $u['sla_paused_at'] = null;
        }
        if ($to === 'resolved') {
            $u['resolved_at'] = now();
        } elseif ($to === 'closed') {
            $u['closed_at'] = now();
            $u['resolved_at'] = $ticket->resolved_at ?? now();
        } elseif (in_array($from, ['resolved', 'closed'], true)) {
            $u['resolved_at'] = null;
            $u['closed_at'] = null;
        }
        $ticket->forceFill($u)->save();
        $this->record($ticket, $from === 'resolved' || $from === 'closed' ? 'reopened' : 'status_changed', $actor, ['from' => $from, 'to' => $to], true);

        if ($to === 'resolved') {
            DB::afterCommit(fn () => Notifier::quietly(fn (Notifier $n) => $this->announceResolved($n, Ticket::query()->findOrFail($ticket->id))));
        }
    }

    private function announceResolved(Notifier $n, Ticket $ticket): void
    {
        $token = $this->surveyToken($ticket);
        $ctx = ['number' => $ticket->number, 'subject' => $ticket->subject, 'ticket_id' => $ticket->id, 'survey_url' => $token ? rtrim((string) config('nelsis.portal_url'), '/').'/support/survey/'.$token : ''];
        if ($ticket->opened_by && ($user = User::query()->find($ticket->opened_by))) {
            $n->send($user, 'support.ticket_resolved', $ctx, 'support.ticket_resolved:'.$ticket->id.':'.$ticket->resolved_at?->getTimestamp(), $ticket->organization_id);
        } elseif ($ticket->requester_email) {
            $this->mailRequester($ticket, "Your message {$ticket->number} was marked resolved", 'We marked your message as resolved.'.($token ? "\nTell us how we did: {$ctx['survey_url']}" : ''));
        }
    }

    /** Creates or refreshes the survey and returns the one-time link token, or null if already answered. */
    private function surveyToken(Ticket $ticket): ?string
    {
        $survey = TicketSurvey::query()->where('ticket_id', $ticket->id)->first();
        if ($survey?->submitted_at) {
            return null;
        }
        $token = Str::random(48);
        TicketSurvey::query()->updateOrCreate(['ticket_id' => $ticket->id], [
            'token_hash' => hash('sha256', $token), 'requested_at' => now(), 'expires_at' => now()->addDays((int) config('nelsis.support.sla.survey_days')),
        ]);
        $this->record($ticket, 'survey_requested', null, null, false);

        return $token;
    }

    /** @param array<string, mixed>|null $data */
    public function record(Ticket $ticket, string $event, ?AuthModel $actor, ?array $data, bool $customerVisible): void
    {
        TicketEvent::query()->create([
            'ticket_id' => $ticket->id, 'actor_type' => $actor?->getMorphClass(), 'actor_id' => $actor ? (string) $actor->getKey() : null,
            'event' => $event, 'data' => $data, 'customer_visible' => $customerVisible,
        ]);
    }

    /** @return iterable<StaffUser> */
    public function departmentStaff(string $departmentId): iterable
    {
        $ids = DB::table('support_department_staff')->where('department_id', $departmentId)->pluck('staff_user_id');
        $q = StaffUser::query()->where('status', 'active');

        return $ids->isNotEmpty() ? $q->whereKey($ids)->get() : $q->whereHas('roles', fn ($r) => $r->where('slug', 'support'))->get();
    }

    /** @return iterable<StaffUser> */
    private function leads(string $departmentId): iterable
    {
        $ids = DB::table('support_department_staff')->where(['department_id' => $departmentId, 'lead' => true])->pluck('staff_user_id');

        return $ids->isNotEmpty() ? StaffUser::query()->whereKey($ids)->where('status', 'active')->get() : StaffUser::query()->where('status', 'active')->whereHas('roles', fn ($r) => $r->whereIn('slug', ['super-admin', 'support']))->get();
    }

    private function mailRequester(Ticket $ticket, string $subject, string $body): void
    {
        Notification::route('mail', $ticket->requester_email)->notifyNow(new TopicMail(['topic' => 'support.guest', 'title' => $subject, 'body' => $body, 'url' => null, 'context' => []]));
    }

    /** @param array<string, mixed> $in */
    private function guestUploader(array $in): AuthModel
    {
        // Guests have no account: uploads are attributed to a throwaway principal keyed by e-mail for quota purposes.
        $guest = new class extends AuthModel
        {
            public function getMorphClass(): string
            {
                return 'guest';
            }
        };
        $guest->setAttribute($guest->getKeyName(), substr(sha1(strtolower((string) ($in['requester_email'] ?? 'guest'))), 0, 26));

        return $guest;
    }
}

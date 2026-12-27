<?php

declare(strict_types=1);

namespace App\Modules\Support\Services;

use App\Core\Database\AuthModel;
use App\Core\Exceptions\ApiException;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Notifications\TopicMail;
use App\Modules\Notifications\Services\Notifier;
use App\Modules\Support\Models\ChatConversation;
use App\Modules\Support\Models\ChatMessage;
use App\Modules\Support\Models\ChatTransfer;
use App\Modules\Support\Models\StaffPresence;
use App\Modules\Support\Models\Ticket;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Live chat. Transport is short polling (the browser asks for messages after the last sequence number
 * every couple of seconds), which works through any proxy and needs no extra server. Agents are routed to the
 * least-loaded online member of the department; when nobody is online the visitor gets the offline form (a ticket).
 *
 * Identity: a signed-in customer is bound to their account and organisation (identity_verified). A visitor
 * who is not signed in is an unverified name and e-mail address, and agents are shown that label.
 */
final class ChatService
{
    public function __construct(private readonly AttachmentVault $vault, private readonly SpamGuard $spam, private readonly TicketService $tickets) {}

    // ---- availability and routing ----------------------------------------------------------------

    /** @return Collection<int, StaffPresence> online agents of the department with room for another chat */
    public function freeAgents(?string $departmentId): Collection
    {
        $fresh = now()->subSeconds((int) config('nelsis.support.chat.presence_ttl_seconds'));
        $members = $departmentId ? DB::table('support_department_staff')->where('department_id', $departmentId)->pluck('staff_user_id') : collect();
        $q = StaffPresence::query()->where('status', 'online')->where('last_seen_at', '>=', $fresh);
        if ($members->isNotEmpty()) {
            $q->whereIn('staff_user_id', $members);
        }
        $load = ChatConversation::query()->where('status', 'active')->whereNotNull('assigned_to')->selectRaw('assigned_to, count(*) as n')->groupBy('assigned_to')->pluck('n', 'assigned_to');

        return $q->get()->filter(fn (StaffPresence $p) => (int) ($load[$p->staff_user_id] ?? 0) < $p->max_chats
            && ($s = StaffUser::query()->find($p->staff_user_id)) && $s->status === 'active' && $s->hasPermission('chat.agent'))
            ->sortBy(fn (StaffPresence $p) => ((int) ($load[$p->staff_user_id] ?? 0)) / max(1, $p->max_chats))->values();
    }

    /** @return array{online:bool, waiting:int} */
    public function availability(?string $departmentId): array
    {
        $fresh = now()->subSeconds((int) config('nelsis.support.chat.presence_ttl_seconds'));
        $anyOnline = StaffPresence::query()->where('status', 'online')->where('last_seen_at', '>=', $fresh)->exists();

        return ['online' => config('nelsis.support.chat.enabled') && $anyOnline && ($this->freeAgents($departmentId)->isNotEmpty() || $this->hasOnlineAgentIn($departmentId)),
            'waiting' => ChatConversation::query()->where('status', 'waiting')->count()];
    }

    private function hasOnlineAgentIn(?string $departmentId): bool
    {
        $fresh = now()->subSeconds((int) config('nelsis.support.chat.presence_ttl_seconds'));
        $q = StaffPresence::query()->where('status', 'online')->where('last_seen_at', '>=', $fresh);
        $members = $departmentId ? DB::table('support_department_staff')->where('department_id', $departmentId)->pluck('staff_user_id') : collect();
        if ($members->isNotEmpty()) {
            $q->whereIn('staff_user_id', $members);
        }

        return $q->exists();
    }

    public function heartbeat(StaffUser $staff, string $status): StaffPresence
    {
        return StaffPresence::query()->updateOrCreate(['staff_user_id' => $staff->id], ['status' => $status, 'last_seen_at' => now()]);
    }

    // ---- visitor side ----------------------------------------------------------------------------

    /**
     * @param  array{name:string, email?:?string, department_id:string, topic?:?string, message:string, honeypot?:?string, form_token?:?string}  $in
     * @return array{conversation:ChatConversation, token:string}
     */
    public function start(array $in, ?User $user, ?string $organizationId, string $ip, ?string $userAgent): array
    {
        if (! config('nelsis.support.chat.enabled') || ! $this->availability($in['department_id'])['online']) {
            throw ApiException::make('chat.offline', 'No agent is online right now. Leave a message and we will reply by email.', 409, ['offline' => true]);
        }
        $email = $user->email ?? ($in['email'] ?? null);
        $this->spam->limit('chat', $ip, $email, $user?->id);
        $assessment = $this->spam->assess('chat', ($in['topic'] ?? '').' '.$in['message'], $ip, ['email' => $email, 'honeypot' => $in['honeypot'] ?? null, 'form_token' => $in['form_token'] ?? null, 'user_id' => $user?->id]);
        if ($assessment['verdict'] !== 'ok') {
            $this->spam->enforce(['verdict' => 'reject'] + $assessment); // a live chat is never held back quietly
        }

        $token = Str::random(48);
        $c = DB::transaction(function () use ($in, $user, $organizationId, $ip, $userAgent, $token, $email) {
            $existing = $user ? ChatConversation::query()->where('user_id', $user->id)->whereIn('status', ['waiting', 'active'])->lockForUpdate()->first() : null;
            if ($existing) {
                $existing->forceFill(['visitor_token_hash' => hash('sha256', $token)])->save();

                return $existing;
            }
            $c = ChatConversation::query()->create([
                'user_id' => $user?->id, 'organization_id' => $organizationId, 'visitor_name' => $user->name ?? $in['name'], 'visitor_email' => $email,
                'identity_verified' => $user !== null, 'visitor_token_hash' => hash('sha256', $token), 'department_id' => $in['department_id'],
                'topic' => $in['topic'] ?? null, 'status' => 'waiting', 'ip' => $ip, 'user_agent' => $userAgent ? mb_substr($userAgent, 0, 255) : null, 'last_message_at' => now(),
            ]);
            ChatMessage::query()->create(['conversation_id' => $c->id, 'sender' => 'customer', 'body' => $in['message']]);

            return $c;
        });
        $this->assign($c);
        $c->refresh();
        if ($c->status === 'waiting') {
            $this->system($c, 'All agents are busy. You are in the queue and the next free agent will join.');
            Notifier::quietly(fn (Notifier $n) => $n->sendToStaff($this->onlineStaff($c->department_id), 'staff.chat_waiting', ['visitor' => $c->visitor_name, 'department' => (string) DB::table('support_departments')->where('id', $c->department_id)->value('name')], 'staff.chat_waiting:'.$c->id));
        }

        return ['conversation' => $c, 'token' => $token];
    }

    public function findByToken(string $id, string $token): ChatConversation
    {
        $c = preg_match('/^[0-9a-z]{26}$/', $id) ? ChatConversation::query()->find($id) : null;
        if (! $c || ! hash_equals($c->visitor_token_hash, hash('sha256', $token))) {
            throw ApiException::make('chat.not_found', 'Conversation not found.', 404);
        }

        return $c;
    }

    // ---- messages --------------------------------------------------------------------------------

    /** @param list<UploadedFile> $files */
    public function post(ChatConversation $c, string $sender, ?StaffUser $staff, string $body, array $files = []): ChatMessage
    {
        $max = (int) config('nelsis.support.chat.max_message_chars');
        $body = trim($body);
        if ($body === '' && $files === []) {
            throw ApiException::make('chat.empty', 'Write a message first.', 422);
        }
        if (mb_strlen($body) > $max) {
            throw ApiException::make('chat.too_long', "Messages can be at most {$max} characters.", 422);
        }
        if ($c->status === 'ended') {
            throw ApiException::make('chat.ended', 'This chat has ended.', 409);
        }
        if ($sender === 'customer' && RateLimiter::tooManyAttempts('chat:msg:'.$c->id, 20)) {
            throw ApiException::make('chat.rate_limited', 'You are sending messages too quickly.', 429);
        }
        if ($sender === 'customer') {
            RateLimiter::hit('chat:msg:'.$c->id, 60);
        }
        if ($sender === 'agent' && $c->assigned_to !== $staff?->id) {
            throw ApiException::make('chat.not_assigned', 'Claim this chat before replying.', 409);
        }

        return DB::transaction(function () use ($c, $sender, $staff, $body, $files) {
            $m = ChatMessage::query()->create(['conversation_id' => $c->id, 'sender' => $sender, 'staff_user_id' => $staff?->id, 'body' => $body]);
            if ($files) {
                $uploader = $staff ?? ($c->user_id ? User::query()->find($c->user_id) : null) ?? $this->guest($c);
                $this->vault->storeMany($files, $uploader, null, $m->id);
            }
            $u = ['last_message_at' => now()];
            if ($sender === 'agent' && $c->first_agent_reply_at === null) {
                $u['first_agent_reply_at'] = now();
            }
            $c->forceFill($u)->save();

            return $m->refresh();
        });
    }

    /** @return array{messages:list<array<string,mixed>>, status:string, agent:?string, ended_by:?string, rating:?int, last_seq:int} */
    public function view(ChatConversation $c, int $afterSeq, bool $agent): array
    {
        $c->forceFill([$agent ? 'agent_seen_at' : 'customer_seen_at' => now()])->saveQuietly();
        $rows = ChatMessage::query()->where('conversation_id', $c->id)->where('seq', '>', $afterSeq)->orderBy('seq')->limit(200)->get();
        $files = DB::table('ticket_attachments')->whereIn('chat_message_id', $rows->pluck('id'))->get(['id', 'chat_message_id', 'original_name', 'size', 'scan_result'])->groupBy('chat_message_id');
        $names = StaffUser::query()->whereKey($rows->pluck('staff_user_id')->filter()->unique())->pluck('name', 'id');

        return [
            'messages' => $rows->map(fn (ChatMessage $m) => [
                'id' => $m->id, 'seq' => (int) $m->seq, 'sender' => $m->sender, 'body' => $m->body, 'at' => $m->created_at?->toIso8601String(),
                'author' => $m->sender === 'agent' ? ($agent ? ($names[$m->staff_user_id] ?? 'Agent') : Str::before((string) ($names[$m->staff_user_id] ?? 'Support'), ' ')) : ($m->sender === 'customer' ? $c->visitor_name : null),
                'files' => collect($files[$m->id] ?? [])->map(fn ($f) => ['id' => $f->id, 'name' => $f->original_name, 'size' => (int) $f->size, 'available' => $f->scan_result === 'clean'])->values(),
            ])->values()->all(),
            'status' => $c->status,
            'agent' => $c->assigned_to ? Str::before((string) StaffUser::query()->whereKey($c->assigned_to)->value('name'), ' ') : null,
            'ended_by' => $c->ended_by, 'rating' => $c->rating, 'last_seq' => (int) ($rows->max('seq') ?? $afterSeq),
        ];
    }

    // ---- agent actions ---------------------------------------------------------------------------

    public function claim(ChatConversation $c, StaffUser $staff): ChatConversation
    {
        return DB::transaction(function () use ($c, $staff) {
            $c = ChatConversation::query()->whereKey($c->id)->lockForUpdate()->firstOrFail();
            if ($c->status === 'ended') {
                throw ApiException::make('chat.ended', 'This chat has ended.', 409);
            }
            if ($c->assigned_to && $c->assigned_to !== $staff->id) {
                throw ApiException::make('chat.taken', 'Another agent is already handling this chat.', 409);
            }
            $this->attach($c, $staff);

            return $c;
        });
    }

    public function transfer(ChatConversation $c, StaffUser $from, ?StaffUser $toStaff, ?string $toDepartment, ?string $reason): ChatConversation
    {
        if ($c->status === 'ended' || $c->assigned_to !== $from->id) {
            throw ApiException::make('chat.cannot_transfer', 'Only the agent handling an open chat can transfer it.', 409);
        }
        if (! $toStaff && ! $toDepartment) {
            throw ApiException::make('chat.transfer_target', 'Choose an agent or a department.', 422);
        }
        if ($toStaff) {
            $presence = StaffPresence::query()->find($toStaff->id);
            if (! $presence || $presence->status !== 'online' || $presence->last_seen_at < now()->subSeconds((int) config('nelsis.support.chat.presence_ttl_seconds')) || ! $toStaff->hasPermission('chat.agent')) {
                throw ApiException::make('chat.agent_unavailable', 'That agent is not online.', 422);
            }
        }
        DB::transaction(function () use ($c, $from, $toStaff, $toDepartment, $reason) {
            ChatTransfer::query()->create(['conversation_id' => $c->id, 'from_staff_id' => $from->id, 'to_staff_id' => $toStaff?->id, 'to_department_id' => $toDepartment, 'reason' => $reason ? mb_substr($reason, 0, 300) : null]);
            $c->forceFill(['assigned_to' => null, 'status' => 'waiting', 'assigned_at' => null] + ($toDepartment ? ['department_id' => $toDepartment] : []))->save();
            if ($toStaff) {
                $this->attach($c, $toStaff, 'You were transferred to '.Str::before($toStaff->name, ' ').'.');
            } else {
                $this->system($c, 'We are transferring you to the '.DB::table('support_departments')->where('id', $toDepartment)->value('name').' team.');
            }
        });
        $c->refresh();
        if ($c->status === 'waiting') {
            $this->assign($c);
        }

        return $c->refresh();
    }

    public function end(ChatConversation $c, string $by, ?string $reason = null): ChatConversation
    {
        if ($c->status === 'ended') {
            return $c;
        }
        $c->forceFill(['status' => 'ended', 'ended_at' => now(), 'ended_by' => $by, 'end_reason' => $reason])->save();
        $this->system($c, match ($reason) {
            'idle' => 'This chat ended because it was quiet for a while.', 'missed' => 'We could not reach an agent.', default => 'The chat has ended.',
        });
        $this->sendTranscript($c);

        return $c;
    }

    public function rate(ChatConversation $c, int $rating): void
    {
        if ($c->rating !== null) {
            throw ApiException::make('chat.rated', 'Thank you, your rating was already received.', 409);
        }
        $c->forceFill(['rating' => $rating])->save();
    }

    public function convertToTicket(ChatConversation $c, ?StaffUser $by, ?string $departmentId = null): Ticket
    {
        if ($c->ticket_id) {
            return Ticket::query()->findOrFail($c->ticket_id);
        }
        $user = $c->user_id ? User::query()->find($c->user_id) : null;
        if (! $user && ! $c->visitor_email) {
            throw ApiException::make('chat.no_contact', 'This visitor left no e-mail address, so a ticket cannot be created.', 422);
        }
        $ticket = $this->tickets->open([
            'subject' => mb_substr($c->topic ?: 'Chat with '.$c->visitor_name, 0, 200), 'message' => "Chat transcript:\n\n".$this->transcript($c),
            'department_id' => $departmentId ?? $c->department_id, 'channel' => 'chat', 'organization_id' => $c->organization_id,
            'requester_name' => $c->visitor_name, 'requester_email' => $c->visitor_email,
        ], $user);
        $c->forceFill(['ticket_id' => $ticket->id])->save();
        if ($by) {
            $this->tickets->record($ticket, 'created_from_chat', $by, ['conversation_id' => $c->id], false);
        }

        return $ticket;
    }

    // ---- housekeeping ----------------------------------------------------------------------------

    /** @return array{offline:int, assigned:int, missed:int, idle:int} */
    public function sweep(): array
    {
        $out = ['offline' => 0, 'assigned' => 0, 'missed' => 0, 'idle' => 0];
        $ttl = now()->subSeconds((int) config('nelsis.support.chat.presence_ttl_seconds'));
        foreach (StaffPresence::query()->where('status', '!=', 'offline')->where(fn ($q) => $q->whereNull('last_seen_at')->orWhere('last_seen_at', '<', $ttl))->get() as $p) {
            $p->forceFill(['status' => 'offline'])->save();
            $out['offline']++;
            foreach (ChatConversation::query()->where(['assigned_to' => $p->staff_user_id, 'status' => 'active'])->get() as $c) {
                $c->forceFill(['assigned_to' => null, 'status' => 'waiting', 'assigned_at' => null])->save();
                $this->system($c, 'Your agent was disconnected. We are finding another agent for you.');
            }
        }
        foreach (ChatConversation::query()->where('status', 'waiting')->orderBy('created_at')->get() as $c) {
            $this->assign($c);
            if ($c->refresh()->status === 'active') {
                $out['assigned']++;
            }
        }
        foreach (ChatConversation::query()->where('status', 'waiting')->where('created_at', '<', now()->subMinutes((int) config('nelsis.support.chat.missed_after_minutes')))->get() as $c) {
            try {
                if ($c->user_id || $c->visitor_email) {
                    $this->convertToTicket($c, null);
                }
            } catch (\Throwable) {
                // the chat still ends below; staff can see it in the history
            }
            $this->end($c, 'system', 'missed');
            $out['missed']++;
        }
        foreach (ChatConversation::query()->whereIn('status', ['waiting', 'active'])->where('last_message_at', '<', now()->subMinutes((int) config('nelsis.support.chat.idle_end_minutes')))->get() as $c) {
            $this->end($c, 'system', 'idle');
            $out['idle']++;
        }

        return $out;
    }

    // ---- internals -------------------------------------------------------------------------------

    /** Gives a waiting conversation to the least-loaded free agent, if there is one. */
    private function assign(ChatConversation $c): void
    {
        DB::transaction(function () use ($c) {
            $c = ChatConversation::query()->whereKey($c->id)->lockForUpdate()->firstOrFail();
            if ($c->status !== 'waiting') {
                return;
            }
            $agent = $this->freeAgents($c->department_id)->first();
            if ($agent && ($staff = StaffUser::query()->find($agent->staff_user_id))) {
                $this->attach($c, $staff);
            }
        });
    }

    private function attach(ChatConversation $c, StaffUser $staff, ?string $note = null): void
    {
        $c->forceFill(['assigned_to' => $staff->id, 'status' => 'active', 'assigned_at' => now()])->save();
        $this->system($c, $note ?? 'You are connected with '.Str::before($staff->name, ' ').' from NELSIS Support.');
    }

    private function system(ChatConversation $c, string $body): void
    {
        ChatMessage::query()->create(['conversation_id' => $c->id, 'sender' => 'system', 'body' => $body]);
        $c->forceFill(['last_message_at' => now()])->saveQuietly();
    }

    /** @return iterable<StaffUser> */
    private function onlineStaff(string $departmentId): iterable
    {
        $ids = $this->freeAgents($departmentId)->pluck('staff_user_id');

        return StaffUser::query()->whereKey($ids)->get();
    }

    private function transcript(ChatConversation $c): string
    {
        $names = StaffUser::query()->whereKey(ChatMessage::query()->where('conversation_id', $c->id)->whereNotNull('staff_user_id')->pluck('staff_user_id'))->pluck('name', 'id');

        return ChatMessage::query()->where('conversation_id', $c->id)->orderBy('seq')->get()->map(fn (ChatMessage $m) => sprintf(
            '[%s] %s: %s', $m->created_at?->utc()->format('H:i'),
            match ($m->sender) {
                'customer' => $c->visitor_name, 'agent' => Str::before((string) ($names[$m->staff_user_id] ?? 'Support'), ' '), default => 'NELSIS'
            }, $m->body,
        ))->implode("\n");
    }

    private function sendTranscript(ChatConversation $c): void
    {
        if (! $c->visitor_email || ChatMessage::query()->where('conversation_id', $c->id)->where('sender', 'agent')->doesntExist()) {
            return;
        }
        Notifier::quietly(function () use ($c) {
            Notification::route('mail', $c->visitor_email)->notifyNow(new TopicMail(['topic' => 'support.chat_transcript', 'title' => 'Your chat with NELSIS Support', 'body' => 'Here is the transcript of your chat on '.$c->created_at?->utc()->format('j M Y').".\n\n".$this->transcript($c), 'url' => null, 'context' => []]));
        });
    }

    private function guest(ChatConversation $c): AuthModel
    {
        $guest = new class extends AuthModel
        {
            public function getMorphClass(): string
            {
                return 'guest';
            }
        };
        $guest->setAttribute($guest->getKeyName(), substr(sha1((string) ($c->visitor_email ?: $c->id)), 0, 26));

        return $guest;
    }
}

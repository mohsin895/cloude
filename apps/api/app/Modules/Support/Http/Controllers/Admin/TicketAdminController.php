<?php

declare(strict_types=1);

namespace App\Modules\Support\Http\Controllers\Admin;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Notifications\Services\Notifier;
use App\Modules\Portal\Services\ListQuery;
use App\Modules\Support\Models\Ticket;
use App\Modules\Support\Models\TicketAttachment;
use App\Modules\Support\Models\TicketMessage;
use App\Modules\Support\Services\AttachmentVault;
use App\Modules\Support\Services\TicketService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The staff ticket queue and ticket workbench. Every change goes through TicketService so history stays complete. */
final class TicketAdminController
{
    public function __construct(private readonly TicketService $tickets, private readonly AttachmentVault $vault) {}

    public function index(Request $request): JsonResponse
    {
        $f = $request->validate([
            'status' => ['sometimes', 'nullable', Rule::in([...TicketService::OPEN, 'resolved', 'closed', 'active'])], 'priority' => ['sometimes', 'nullable', Rule::in(['low', 'normal', 'high', 'urgent'])],
            'department' => ['sometimes', 'nullable', 'string', 'max:40'], 'assigned' => ['sometimes', 'nullable', 'string', 'max:26'], 'escalated' => ['sometimes', 'nullable', 'boolean'],
            'sla' => ['sometimes', 'nullable', Rule::in(['breached', 'at_risk'])], 'spam' => ['sometimes', 'nullable', 'boolean'], 'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'sort' => ['sometimes', Rule::in(['due', 'updated', 'created', 'priority'])],
        ]);
        $me = $request->user();
        $q = DB::table('tickets as t')->join('support_departments as d', 'd.id', '=', 't.department_id')
            ->leftJoin('support_categories as c', 'c.id', '=', 't.category_id')->leftJoin('organizations as o', 'o.id', '=', 't.organization_id')
            ->leftJoin('users as u', 'u.id', '=', 't.opened_by')->leftJoin('staff_users as s', 's.id', '=', 't.assigned_to')
            ->where('t.is_spam', (bool) ($f['spam'] ?? false))
            ->when($f['status'] ?? null, fn ($q, $v) => $v === 'active' ? $q->whereIn('t.status', TicketService::OPEN) : $q->where('t.status', $v))
            ->when($f['priority'] ?? null, fn ($q, $v) => $q->where('t.priority', $v))
            ->when($f['department'] ?? null, fn ($q, $v) => $q->where('d.slug', $v))
            ->when($f['assigned'] ?? null, fn ($q, $v) => match ($v) {
                'me' => $q->where('t.assigned_to', $me->id), 'none' => $q->whereNull('t.assigned_to'), default => $q->where('t.assigned_to', $v)
            })
            ->when(array_key_exists('escalated', $f) && $f['escalated'], fn ($q) => $q->where('t.escalation_level', '>', 0))
            ->when(($f['sla'] ?? null) === 'breached', fn ($q) => $q->whereIn('t.status', TicketService::OPEN)->where(fn ($w) => $w->whereNotNull('t.first_response_breached_at')->orWhereNotNull('t.resolution_breached_at')))
            ->when(($f['sla'] ?? null) === 'at_risk', fn ($q) => $q->whereIn('t.status', TicketService::OPEN)->whereNull('t.first_response_breached_at')->whereNull('t.first_responded_at')
                ->whereRaw('t.first_response_due_at is not null and now() > t.created_at + (t.first_response_due_at - t.created_at) * 0.8'))
            ->when($f['search'] ?? null, fn ($q, $s) => $q->where(fn ($w) => $w->where('t.subject', 'ilike', ListQuery::like($s))->orWhere('t.number', 'ilike', ListQuery::like($s))
                ->orWhere('o.name', 'ilike', ListQuery::like($s))->orWhere('u.email', 'ilike', ListQuery::like($s))->orWhere('t.requester_email', 'ilike', ListQuery::like($s))))
            ->select('t.*', 'd.name as department', 'c.name as category', 'o.name as organization', 'u.name as user_name', 'u.email as user_email', 's.name as assignee');
        match ($f['sort'] ?? 'due') {
            'created' => $q->orderByDesc('t.created_at'), 'updated' => $q->orderByDesc('t.updated_at'),
            'priority' => $q->orderByRaw("array_position(array['urgent','high','normal','low']::varchar[], t.priority::varchar)")->orderBy('t.created_at'),
            default => $q->orderByRaw('t.first_response_due_at asc nulls last')->orderBy('t.created_at'),
        };

        $open = fn () => DB::table('tickets')->where('is_spam', false)->whereIn('status', TicketService::OPEN);

        return ApiResponse::ok($q->paginate(25)->through(fn ($t) => $this->row($t)), ['summary' => [
            'open' => $open()->count(), 'unassigned' => $open()->whereNull('assigned_to')->count(), 'mine' => $open()->where('assigned_to', $me->id)->count(),
            'breached' => $open()->where(fn ($w) => $w->whereNotNull('first_response_breached_at')->orWhereNotNull('resolution_breached_at'))->count(),
            'escalated' => $open()->where('escalation_level', '>', 0)->count(), 'spam_held' => DB::table('tickets')->where('is_spam', true)->whereIn('status', TicketService::OPEN)->count(),
        ]]);
    }

    public function show(Request $request, string $ticket): JsonResponse
    {
        $t = $this->find($ticket);
        $row = DB::table('tickets as t')->join('support_departments as d', 'd.id', '=', 't.department_id')->leftJoin('support_categories as c', 'c.id', '=', 't.category_id')
            ->leftJoin('organizations as o', 'o.id', '=', 't.organization_id')->leftJoin('users as u', 'u.id', '=', 't.opened_by')->leftJoin('staff_users as s', 's.id', '=', 't.assigned_to')
            ->where('t.id', $t->id)->select('t.*', 'd.name as department', 'c.name as category', 'o.name as organization', 'u.name as user_name', 'u.email as user_email', 's.name as assignee')->first();
        $messages = TicketMessage::query()->where('ticket_id', $t->id)->orderBy('created_at')->orderBy('id')->get();
        $users = DB::table('users')->whereIn('id', $messages->where('author_type', 'users')->pluck('author_id'))->pluck('name', 'id');
        $staff = StaffUser::query()->whereIn('id', $messages->where('author_type', 'staff_users')->pluck('author_id'))->pluck('name', 'id');
        $files = DB::table('ticket_attachments')->whereIn('ticket_message_id', $messages->pluck('id'))->get()->groupBy('ticket_message_id');
        $survey = DB::table('ticket_surveys')->where('ticket_id', $t->id)->first();
        $actors = StaffUser::query()->pluck('name', 'id');

        return ApiResponse::ok($this->row($row) + [
            'requester' => ['name' => $row->user_name ?? $row->requester_name, 'email' => $row->user_email ?? $row->requester_email, 'verified_account' => $row->opened_by !== null, 'user_id' => $row->opened_by, 'organization_id' => $row->organization_id],
            'service_id' => $row->service_id, 'spam_score' => (int) $row->spam_score, 'is_spam' => (bool) $row->is_spam,
            'chat_conversation_id' => DB::table('chat_conversations')->where('ticket_id', $t->id)->value('id'),
            'messages' => $messages->map(fn (TicketMessage $m) => [
                'id' => $m->id, 'body' => $m->body, 'internal' => $m->internal, 'at' => $m->created_at?->toIso8601String(), 'from_staff' => $m->author_type === 'staff_users',
                'author' => $m->author_type === 'staff_users' ? ($staff[$m->author_id] ?? 'Former staff') : ($m->author_type === 'users' ? ($users[$m->author_id] ?? 'Former member') : ($row->requester_name ?? 'Visitor')),
                'files' => collect($files[$m->id] ?? [])->map(fn ($a) => ['id' => $a->id, 'name' => $a->original_name, 'size' => (int) $a->size, 'scan' => $a->scan_result, 'scanner' => $a->scanner, 'sha256' => $a->sha256])->values(),
            ]),
            'history' => DB::table('ticket_events')->where('ticket_id', $t->id)->orderBy('created_at')->get()->map(fn ($e) => [
                'event' => $e->event, 'at' => CarbonImmutable::parse($e->created_at)->toIso8601String(), 'customer_visible' => (bool) $e->customer_visible,
                'actor' => $e->actor_type === 'staff_users' ? ($actors[$e->actor_id] ?? 'Staff') : ($e->actor_type === 'users' ? 'Customer' : 'System'), 'data' => $e->data ? json_decode($e->data, true) : null,
            ])->values(),
            'survey' => $survey ? ['rating' => $survey->rating, 'comment' => $survey->comment, 'submitted_at' => $survey->submitted_at ? CarbonImmutable::parse($survey->submitted_at)->toIso8601String() : null] : null,
            'canned' => DB::table('canned_responses')->where(fn ($q) => $q->whereNull('department_id')->orWhere('department_id', $t->department_id))->orderBy('title')->get(['id', 'title', 'body']),
        ]);
    }

    public function reply(Request $request, string $ticket): JsonResponse
    {
        $d = $request->validate(['message' => ['required', 'string', 'min:1', 'max:20000'], 'internal' => ['sometimes', 'boolean'], 'files' => ['sometimes', 'array', 'max:5'], 'files.*' => ['file']]);
        $t = $this->find($ticket);
        $this->tickets->reply($t, $request->user(), $d['message'], (bool) ($d['internal'] ?? false), (array) $request->file('files', []));

        return $this->show($request, $ticket);
    }

    public function update(Request $request, string $ticket): JsonResponse
    {
        $d = $request->validate([
            'status' => ['sometimes', Rule::in([...TicketService::OPEN, 'resolved', 'closed'])], 'priority' => ['sometimes', Rule::in(['low', 'normal', 'high', 'urgent'])],
            'department_id' => ['sometimes', 'string', Rule::exists('support_departments', 'id')], 'category_id' => ['sometimes', 'nullable', 'string', Rule::exists('support_categories', 'id')],
            'assigned_to' => ['sometimes', 'nullable', 'string', Rule::exists('staff_users', 'id')],
        ]);
        $t = $this->find($ticket);
        $actor = $request->user();
        // A form sends every field; only real changes may act (a department "move" would otherwise reset the SLA).
        foreach (['status', 'priority', 'department_id'] as $k) {
            if (isset($d[$k]) && $d[$k] === $t->{$k}) {
                unset($d[$k]);
            }
        }
        if (array_key_exists('assigned_to', $d) && $d['assigned_to'] === $t->assigned_to) {
            unset($d['assigned_to']);
        }
        if (array_key_exists('category_id', $d) && ! isset($d['department_id']) && $d['category_id'] === $t->category_id) {
            unset($d['category_id']);
        }
        if (isset($d['department_id'])) {
            $this->tickets->moveDepartment($t, $d['department_id'], $d['category_id'] ?? null, $actor);
        } elseif (array_key_exists('category_id', $d)) {
            $this->tickets->setCategory($t, $d['category_id'], $actor);
        }
        if (isset($d['priority'])) {
            $this->tickets->setPriority($t->refresh(), $d['priority'], $actor);
        }
        if (array_key_exists('assigned_to', $d)) {
            $this->tickets->assign($t->refresh(), $d['assigned_to'] ? StaffUser::query()->findOrFail($d['assigned_to']) : null, $actor);
        }
        if (isset($d['status'])) {
            $this->tickets->setStatus($t->refresh(), $d['status'], $actor);
        }

        return $this->show($request, $ticket);
    }

    public function escalate(Request $request, string $ticket): JsonResponse
    {
        $d = $request->validate(['level' => ['required', 'integer', 'between:1,3'], 'reason' => ['required', 'string', 'min:5', 'max:500']]);
        $this->tickets->escalate($this->find($ticket), (int) $d['level'], $request->user(), $d['reason']);

        return $this->show($request, $ticket);
    }

    /** Release a held-as-spam ticket to the queue, or hold a ticket as spam. */
    public function spam(Request $request, string $ticket): JsonResponse
    {
        $d = $request->validate(['spam' => ['required', 'boolean']]);
        $t = $this->find($ticket);
        if ($t->is_spam !== (bool) $d['spam']) {
            $t->forceFill(['is_spam' => (bool) $d['spam']])->save();
            $this->tickets->record($t, $d['spam'] ? 'marked_spam' : 'marked_not_spam', $request->user(), null, false);
            if (! $d['spam']) {
                Notifier::quietly(fn (Notifier $n) => $n->sendToStaff($this->tickets->departmentStaff($t->department_id), 'staff.ticket_new', ['number' => $t->number, 'subject' => $t->subject, 'ticket_id' => $t->id, 'priority' => ucfirst($t->priority), 'department' => 'released from spam review'], 'staff.ticket_new:'.$t->id));
            }
        }

        return $this->show($request, $ticket);
    }

    public function attachment(string $ticket, string $attachment): StreamedResponse
    {
        $t = $this->find($ticket);
        $a = preg_match('/^[0-9a-z]{26}$/', $attachment) ? TicketAttachment::query()->whereKey($attachment)->whereIn('ticket_message_id', TicketMessage::query()->where('ticket_id', $t->id)->select('id'))->first() : null;

        return $this->vault->download($a ?? throw ApiException::make('attachment.not_found', 'File not found.', 404));
    }

    /** Service quality: SLA compliance, CSAT and chat ratings over a period. */
    public function stats(Request $request): JsonResponse
    {
        $days = max(1, min(365, (int) $request->query('days', 30)));
        $since = now()->subDays($days);
        $t = fn () => DB::table('tickets')->where('is_spam', false)->where('created_at', '>=', $since);
        $responded = $t()->whereNotNull('first_responded_at')->count();
        $firstOk = $t()->whereNotNull('first_responded_at')->whereRaw('first_responded_at <= first_response_due_at')->count();
        $survey = DB::table('ticket_surveys')->whereNotNull('submitted_at')->where('submitted_at', '>=', $since);

        return ApiResponse::ok([
            'days' => $days, 'tickets' => $t()->count(), 'resolved' => $t()->whereIn('status', ['resolved', 'closed'])->count(),
            'first_response_within_sla_pct' => $responded ? round(100 * $firstOk / $responded, 1) : null,
            'breached' => $t()->where(fn ($w) => $w->whereNotNull('first_response_breached_at')->orWhereNotNull('resolution_breached_at'))->count(),
            'avg_first_response_minutes' => ($v = $t()->whereNotNull('first_responded_at')->selectRaw('avg(extract(epoch from (first_responded_at - created_at)))/60 as m')->value('m')) !== null ? round((float) $v, 1) : null,
            'csat' => ['responses' => (clone $survey)->count(), 'average' => ($a = (clone $survey)->avg('rating')) !== null ? round((float) $a, 2) : null,
                'distribution' => (clone $survey)->selectRaw('rating, count(*) as n')->groupBy('rating')->orderBy('rating')->pluck('n', 'rating')],
            'chat' => ['conversations' => DB::table('chat_conversations')->where('created_at', '>=', $since)->count(), 'avg_rating' => ($r = DB::table('chat_conversations')->where('created_at', '>=', $since)->whereNotNull('rating')->avg('rating')) !== null ? round((float) $r, 2) : null],
        ]);
    }

    private function find(string $id): Ticket
    {
        return preg_match('/^[0-9a-z]{26}$/', $id) ? (Ticket::query()->find($id) ?? throw ApiException::make('ticket.not_found', 'Ticket not found.', 404)) : throw ApiException::make('ticket.not_found', 'Ticket not found.', 404);
    }

    /** @return array<string, mixed> */
    private function row(object $t): array
    {
        $open = in_array($t->status, TicketService::OPEN, true);
        $created = CarbonImmutable::parse($t->created_at);
        $state = fn (?string $due, ?string $done, ?string $breachedAt) => ! $open ? 'closed' : ($done ? 'met' : ($t->sla_paused_at ? 'paused' : ($breachedAt || ($due && CarbonImmutable::parse($due)->isPast()) ? 'breached' : ($due && now()->greaterThan($created->addSeconds((int) (0.8 * $created->diffInSeconds(CarbonImmutable::parse($due))))) ? 'at_risk' : 'ok'))));
        $iso = fn (?string $v) => $v ? CarbonImmutable::parse($v)->toIso8601String() : null;

        return [
            'id' => $t->id, 'number' => $t->number, 'subject' => $t->subject, 'status' => $t->status, 'priority' => $t->priority, 'channel' => $t->channel,
            'department' => $t->department ?? null, 'category' => $t->category ?? null, 'assignee' => $t->assignee ?? null, 'assigned_to' => $t->assigned_to,
            'customer' => $t->organization ?? $t->user_name ?? $t->requester_name ?? $t->requester_email, 'customer_email' => $t->user_email ?? $t->requester_email,
            'escalation_level' => (int) $t->escalation_level, 'created_at' => $iso($t->created_at), 'updated_at' => $iso($t->updated_at),
            'sla' => [
                'first_response_due_at' => $iso($t->first_response_due_at), 'resolution_due_at' => $iso($t->resolution_due_at), 'first_responded_at' => $iso($t->first_responded_at),
                'paused' => $t->sla_paused_at !== null, 'first_response' => $state($t->first_response_due_at, $t->first_responded_at, $t->first_response_breached_at),
                'resolution' => $state($t->resolution_due_at, in_array($t->status, ['resolved', 'closed'], true) ? $t->resolved_at : null, $t->resolution_breached_at),
            ],
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Portal\Http\Controllers;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Core\Support\Time\TimePresenter;
use App\Modules\Companies\Services\OrganizationContext;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Identity\Models\User;
use App\Modules\Portal\Services\ListQuery;
use App\Modules\Support\Models\ChatConversation;
use App\Modules\Support\Models\Ticket;
use App\Modules\Support\Models\TicketAttachment;
use App\Modules\Support\Models\TicketMessage;
use App\Modules\Support\Models\TicketSurvey;
use App\Modules\Support\Services\AttachmentVault;
use App\Modules\Support\Services\ChatService;
use App\Modules\Support\Services\SpamGuard;
use App\Modules\Support\Services\TicketService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Customer support tickets. Customers never see internal staff notes. Response targets come from the
 * SLA policy for the ticket's priority, when staff have configured one.
 */
final class SupportController
{
    private const OPEN = ['open', 'awaiting_customer', 'awaiting_staff', 'on_hold'];

    public function __construct(private readonly TimePresenter $time, private readonly TicketService $tickets, private readonly SpamGuard $spam, private readonly AttachmentVault $vault, private readonly ChatService $chat) {}

    public function departments(): JsonResponse
    {
        $cats = DB::table('support_categories')->where('active', true)->orderBy('sort')->get(['id', 'department_id', 'name'])->groupBy('department_id');

        return ApiResponse::ok(DB::table('support_departments')->where('active', true)->orderBy('sort')->get(['id', 'slug', 'name'])
            ->map(fn ($d) => ['id' => $d->id, 'slug' => $d->slug, 'name' => $d->name, 'categories' => collect($cats[$d->id] ?? [])->map(fn ($c) => ['id' => $c->id, 'name' => $c->name])->values()]));
    }

    public function index(Request $request): Response
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('support.view');
        $f = $request->validate([
            'status' => ['sometimes', 'nullable', Rule::in([...self::OPEN, 'resolved', 'closed', 'active'])],
            'priority' => ['sometimes', 'nullable', Rule::in(['low', 'normal', 'high', 'urgent'])],
            'department' => ['sometimes', 'nullable', 'string', 'max:40'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);
        $q = DB::table('tickets as t')->join('support_departments as d', 'd.id', '=', 't.department_id')->where('t.organization_id', $ctx->organization->id)
            ->when($f['status'] ?? null, fn ($q, $s) => $s === 'active' ? $q->whereIn('t.status', self::OPEN) : $q->where('t.status', $s))
            ->when($f['priority'] ?? null, fn ($q, $p) => $q->where('t.priority', $p))
            ->when($f['department'] ?? null, fn ($q, $d) => $q->where('d.slug', $d))
            ->when($f['search'] ?? null, fn ($q, $s) => $q->where(fn ($w) => $w->where('t.subject', 'ilike', ListQuery::like($s))->orWhere('t.number', 'ilike', ListQuery::like($s))))
            ->select('t.*', 'd.name as department', DB::raw('(select max(m.created_at) from ticket_messages m where m.ticket_id = t.id and not m.internal) as last_activity'));
        ListQuery::sort($q, $request, ['updated_at' => 'last_activity', 'created_at' => 't.created_at', 'priority' => DB::raw("array_position(array['low','normal','high','urgent']::varchar[], t.priority::varchar)")], '-updated_at');

        if (ListQuery::wantsCsv($request)) {
            return ListQuery::csv('tickets', ['Number', 'Subject', 'Status', 'Priority', 'Department', 'Opened', 'Last activity'], (function () use ($q) {
                foreach ($q->limit(ListQuery::CSV_LIMIT)->cursor() as $t) {
                    yield [$t->number, $t->subject, $t->status, $t->priority, $t->department, $this->iso($t->created_at), $this->iso($t->last_activity)];
                }
            })());
        }

        return ApiResponse::ok($q->paginate(ListQuery::perPage($request))->through(fn ($t) => $this->row($t)), ['can_manage' => $ctx->can('support.manage')]);
    }

    public function store(Request $request): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('support.manage');
        $data = $request->validate([
            'subject' => ['required', 'string', 'min:4', 'max:200'],
            'department_id' => ['required', 'string', Rule::exists('support_departments', 'id')->where('active', true)],
            'category_id' => ['sometimes', 'nullable', 'string', Rule::exists('support_categories', 'id')->where('active', true)],
            'priority' => ['sometimes', Rule::in(['low', 'normal', 'high', 'urgent'])],
            'service_id' => ['sometimes', 'nullable', 'string', Rule::exists('services', 'id')->where('organization_id', $ctx->organization->id)],
            'message' => ['required', 'string', 'min:10', 'max:20000'],
            'files' => ['sometimes', 'array', 'max:5'], 'files.*' => ['file'],
        ]);
        $this->spam->limit('ticket', (string) $request->ip(), $request->user()->email, $request->user()->id);
        $assessment = $this->spam->assess('ticket', $data['subject']."\n".$data['message'], (string) $request->ip(), ['email' => $request->user()->email, 'user_id' => $request->user()->id]);
        $this->spam->enforce($assessment);

        $ticket = $this->tickets->open($data + ['organization_id' => $ctx->organization->id, 'channel' => 'portal', 'spam' => $assessment], $request->user(), (array) $request->file('files', []));

        return ApiResponse::created(['id' => $ticket->id, 'number' => $ticket->number]);
    }

    public function show(Request $request, string $organization, string $ticket): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('support.view');
        $t = $this->find($ctx, $ticket);
        $messages = TicketMessage::query()->where('ticket_id', $t->id)->where('internal', false)->orderBy('created_at')->orderBy('id')->get();
        $users = User::query()->whereKey($messages->where('author_type', (new User)->getMorphClass())->pluck('author_id'))->pluck('name', 'id');
        $staff = StaffUser::query()->whereKey($messages->where('author_type', (new StaffUser)->getMorphClass())->pluck('author_id'))->pluck('name', 'id');

        $files = DB::table('ticket_attachments')->whereIn('ticket_message_id', $messages->pluck('id'))->get(['id', 'ticket_message_id', 'original_name', 'size', 'scan_result'])->groupBy('ticket_message_id');
        $survey = TicketSurvey::query()->where('ticket_id', $t->id)->first();

        return ApiResponse::ok($this->row($t) + [
            'category' => $t->category_id ? DB::table('support_categories')->where('id', $t->category_id)->value('name') : null,
            'resolution_due_at' => $this->iso($t->resolution_due_at),
            'history' => DB::table('ticket_events')->where('ticket_id', $t->id)->where('customer_visible', true)->orderBy('created_at')->get()
                ->map(fn ($e) => ['event' => $e->event, 'at' => $this->iso($e->created_at), 'data' => $this->publicEventData($e)])->values(),
            'survey' => $survey ? ['open' => $survey->submitted_at === null && $survey->expires_at->isFuture(), 'rating' => $survey->rating] : null,
            'service' => $t->service_id ? DB::table('services as s')->join('plans as p', 'p.id', '=', 's.plan_id')->where('s.id', $t->service_id)->first(['s.id', DB::raw('coalesce(s.label, p.name) as name')]) : null,
            'first_response_due_at' => $this->iso($t->first_response_due_at),
            'messages' => $messages->map(fn (TicketMessage $m) => [
                'id' => $m->id, 'body' => $m->body, 'at' => $this->time->iso($m->created_at),
                'files' => collect($files[$m->id] ?? [])->map(fn ($f) => ['id' => $f->id, 'name' => $f->original_name, 'size' => (int) $f->size, 'available' => $f->scan_result === 'clean'])->values(),
                'from_staff' => $m->author_type === (new StaffUser)->getMorphClass(),
                'author' => $m->author_type === (new StaffUser)->getMorphClass() ? 'NELSIS Support'.(isset($staff[$m->author_id]) ? ' · '.Str::before($staff[$m->author_id], ' ') : '') : ($users[$m->author_id] ?? 'Former member'),
            ]),
            'can_reply' => $ctx->can('support.manage') && $t->status !== 'closed',
        ]);
    }

    public function reply(Request $request, string $organization, string $ticket): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('support.manage');
        $data = $request->validate(['message' => ['required', 'string', 'min:2', 'max:20000'], 'files' => ['sometimes', 'array', 'max:5'], 'files.*' => ['file']]);
        $t = Ticket::query()->findOrFail($this->find($ctx, $ticket)->id);
        $this->spam->limit('ticket', (string) $request->ip(), null, $request->user()->id);
        $this->tickets->reply($t, $request->user(), $data['message'], false, (array) $request->file('files', []));

        return $this->show($request, $organization, $ticket);
    }

    public function close(Request $request, string $organization, string $ticket): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('support.manage');
        $t = Ticket::query()->findOrFail($this->find($ctx, $ticket)->id);
        $this->tickets->setStatus($t, 'closed', $request->user());

        return $this->show($request, $organization, $ticket);
    }

    public function survey(Request $request, string $organization, string $ticket): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('support.manage');
        $d = $request->validate(['rating' => ['required', 'integer', 'between:1,5'], 'comment' => ['sometimes', 'nullable', 'string', 'max:2000']]);
        $t = $this->find($ctx, $ticket);
        $survey = TicketSurvey::query()->where('ticket_id', $t->id)->first() ?? throw ApiException::make('survey.not_requested', 'This ticket has no open survey.', 404);
        $this->tickets->submitSurvey($survey, (int) $d['rating'], $d['comment'] ?? null);

        return $this->show($request, $organization, $ticket);
    }

    public function attachment(Request $request, string $organization, string $ticket, string $attachment): StreamedResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('support.view');
        $t = $this->find($ctx, $ticket);
        $a = preg_match('/^[0-9a-z]{26}$/', $attachment)
            ? TicketAttachment::query()->whereKey($attachment)->whereIn('ticket_message_id', TicketMessage::query()->where('ticket_id', $t->id)->where('internal', false)->select('id'))->first() : null;

        return $this->vault->download($a ?? throw ApiException::make('attachment.not_found', 'File not found.', 404));
    }

    /** The customer's chat history (conversations started while signed in to this organisation). */
    public function chats(Request $request): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('support.view');

        return ApiResponse::ok(DB::table('chat_conversations')->where('user_id', $request->user()->id)->where('organization_id', $ctx->organization->id)->orderByDesc('created_at')->limit(50)
            ->get(['id', 'topic', 'status', 'created_at', 'ended_at', 'ticket_id'])->map(fn ($c) => ['id' => $c->id, 'topic' => $c->topic, 'status' => $c->status, 'started_at' => $this->iso($c->created_at), 'ended_at' => $this->iso($c->ended_at), 'ticket_id' => $c->ticket_id]));
    }

    public function chat(Request $request, string $organization, string $conversation): JsonResponse
    {
        $ctx = OrganizationContext::of($request);
        $ctx->authorize('support.view');
        $c = preg_match('/^[0-9a-z]{26}$/', $conversation) ? ChatConversation::query()->where(['id' => $conversation, 'user_id' => $request->user()->id, 'organization_id' => $ctx->organization->id])->first() : null;

        return ApiResponse::ok($this->chat->view($c ?? throw ApiException::make('chat.not_found', 'Conversation not found.', 404), 0, false) + ['topic' => $c->topic]);
    }

    private function find(OrganizationContext $ctx, string $id): object
    {
        $t = preg_match('/^[0-9a-z]{26}$/', $id)
            ? DB::table('tickets as t')->join('support_departments as d', 'd.id', '=', 't.department_id')->where(['t.organization_id' => $ctx->organization->id, 't.id' => $id])
                ->select('t.*', 'd.name as department', DB::raw('(select max(m.created_at) from ticket_messages m where m.ticket_id = t.id and not m.internal) as last_activity'))->first()
            : null;

        return $t ?? throw ApiException::make('ticket.not_found', 'Ticket not found.', 404);
    }

    /** @return array<string, mixed> */
    private function row(object $t): array
    {
        return [
            'id' => $t->id, 'number' => $t->number, 'subject' => $t->subject, 'status' => $t->status, 'priority' => $t->priority,
            'department' => $t->department, 'service_id' => $t->service_id,
            'created_at' => $this->iso($t->created_at), 'last_activity_at' => $this->iso($t->last_activity ?? $t->created_at),
        ];
    }

    /** @return array<string, mixed>|null only the parts of an event a customer may see */
    private function publicEventData(object $e): ?array
    {
        $d = $e->data ? json_decode((string) $e->data, true) : null;
        if (! is_array($d)) {
            return null;
        }

        return array_intersect_key($d, array_flip(['from', 'to', 'priority', 'channel', 'attachments']));
    }

    private function iso(?string $ts): ?string
    {
        return $ts ? $this->time->iso(CarbonImmutable::parse($ts)) : null;
    }
}

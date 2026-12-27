<?php

declare(strict_types=1);

namespace App\Modules\Support\Http\Controllers\Admin;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Support\Models\ChatConversation;
use App\Modules\Support\Models\TicketAttachment;
use App\Modules\Support\Services\AttachmentVault;
use App\Modules\Support\Services\ChatService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The agent side of live chat. Every endpoint is for a staff member holding chat.agent. */
final class ChatAdminController
{
    public function __construct(private readonly ChatService $chat, private readonly AttachmentVault $vault) {}

    /** Agents call this on a short interval; it is also the presence heartbeat. */
    public function presence(Request $request): JsonResponse
    {
        $d = $request->validate(['status' => ['required', Rule::in(['online', 'away', 'offline'])]]);
        $p = $this->chat->heartbeat($request->user(), $d['status']);

        return ApiResponse::ok(['status' => $p->status, 'max_chats' => (int) $p->max_chats] + $this->queue($request)->getData(true)['data']);
    }

    public function queue(Request $request): JsonResponse
    {
        $me = $request->user();
        $row = fn ($c) => [
            'id' => $c->id, 'name' => $c->visitor_name, 'email' => $c->visitor_email, 'verified' => (bool) $c->identity_verified, 'topic' => $c->topic,
            'department' => $c->department, 'status' => $c->status, 'assigned_to' => $c->assigned_to, 'agent' => $c->agent,
            'started_at' => $c->created_at ? CarbonImmutable::parse($c->created_at)->toIso8601String() : null,
            'unread' => (int) $c->unread,
        ];
        $base = fn () => DB::table('chat_conversations as c')->leftJoin('support_departments as d', 'd.id', '=', 'c.department_id')->leftJoin('staff_users as s', 's.id', '=', 'c.assigned_to')
            ->select('c.*', 'd.name as department', 's.name as agent')
            ->selectRaw('(select count(*) from chat_messages m where m.conversation_id = c.id and m.sender = ? and (c.agent_seen_at is null or m.created_at > c.agent_seen_at)) as unread', ['customer']);
        $deptIds = DB::table('support_department_staff')->where('staff_user_id', $me->id)->pluck('department_id');

        return ApiResponse::ok([
            'waiting' => $base()->where('c.status', 'waiting')->when($deptIds->isNotEmpty() && ! $me->hasPermission('support.manage'), fn ($q) => $q->where(fn ($w) => $w->whereIn('c.department_id', $deptIds)->orWhereNull('c.department_id')))->orderBy('c.created_at')->get()->map($row)->values(),
            'mine' => $base()->where('c.status', 'active')->where('c.assigned_to', $me->id)->orderBy('c.created_at')->get()->map($row)->values(),
            'others' => $me->hasPermission('support.manage') ? $base()->where('c.status', 'active')->where('c.assigned_to', '!=', $me->id)->orderBy('c.created_at')->limit(50)->get()->map($row)->values() : [],
        ]);
    }

    public function history(Request $request): JsonResponse
    {
        $f = $request->validate(['search' => ['sometimes', 'nullable', 'string', 'max:100'], 'mine' => ['sometimes', 'boolean']]);
        $q = DB::table('chat_conversations as c')->leftJoin('staff_users as s', 's.id', '=', 'c.assigned_to')->leftJoin('support_departments as d', 'd.id', '=', 'c.department_id')
            ->where('c.status', 'ended')->select('c.id', 'c.visitor_name', 'c.visitor_email', 'c.topic', 'c.rating', 'c.ended_by', 'c.end_reason', 'c.created_at', 'c.ended_at', 'c.ticket_id', 's.name as agent', 'd.name as department')
            ->when($f['search'] ?? null, fn ($q, $s) => $q->where(fn ($w) => $w->where('c.visitor_name', 'ilike', '%'.addcslashes($s, '%_\\').'%')->orWhere('c.visitor_email', 'ilike', '%'.addcslashes($s, '%_\\').'%')->orWhere('c.topic', 'ilike', '%'.addcslashes($s, '%_\\').'%')))
            ->when($f['mine'] ?? false, fn ($q) => $q->where('c.assigned_to', $request->user()->id))->orderByDesc('c.ended_at');

        return ApiResponse::ok($q->paginate(25));
    }

    public function show(Request $request, string $conversation): JsonResponse
    {
        $c = $this->find($conversation);
        $after = (int) $request->query('after', 0);

        return ApiResponse::ok($this->chat->view($c, $after, true) + [
            'id' => $c->id, 'topic' => $c->topic, 'assigned_to' => $c->assigned_to,
            'visitor' => ['name' => $c->visitor_name, 'email' => $c->visitor_email, 'verified' => (bool) $c->identity_verified, 'user_id' => $c->user_id, 'organization_id' => $c->organization_id,
                'organization' => $c->organization_id ? DB::table('organizations')->where('id', $c->organization_id)->value('name') : null],
            'ticket_id' => $c->ticket_id, 'department_id' => $c->department_id,
        ]);
    }

    public function claim(Request $request, string $conversation): JsonResponse
    {
        $this->chat->claim($this->find($conversation), $request->user());

        return $this->show($request, $conversation);
    }

    public function send(Request $request, string $conversation): JsonResponse
    {
        $d = $request->validate(['body' => ['sometimes', 'nullable', 'string', 'max:4000'], 'files' => ['sometimes', 'array', 'max:3'], 'files.*' => ['file']]);
        $c = $this->find($conversation);
        $this->chat->post($c, 'agent', $request->user(), (string) ($d['body'] ?? ''), (array) $request->file('files', []));

        return $this->show($request, $conversation);
    }

    public function transfer(Request $request, string $conversation): JsonResponse
    {
        $d = $request->validate(['staff_id' => ['sometimes', 'nullable', 'string', Rule::exists('staff_users', 'id')], 'department_id' => ['sometimes', 'nullable', 'string', Rule::exists('support_departments', 'id')], 'reason' => ['sometimes', 'nullable', 'string', 'max:300']]);
        if (empty($d['staff_id']) && empty($d['department_id'])) {
            throw ApiException::make('chat.transfer_target_required', 'Choose an agent or a department to transfer to.', 422);
        }
        $this->chat->transfer($this->find($conversation), $request->user(), ! empty($d['staff_id']) ? StaffUser::query()->findOrFail($d['staff_id']) : null, $d['department_id'] ?? null, $d['reason'] ?? null);

        return $this->show($request, $conversation);
    }

    public function end(Request $request, string $conversation): JsonResponse
    {
        $this->chat->end($this->find($conversation), 'agent');

        return $this->show($request, $conversation);
    }

    public function toTicket(Request $request, string $conversation): JsonResponse
    {
        $d = $request->validate(['department_id' => ['sometimes', 'nullable', 'string', Rule::exists('support_departments', 'id')]]);
        $t = $this->chat->convertToTicket($this->find($conversation), $request->user(), $d['department_id'] ?? null);

        return ApiResponse::created(['ticket_id' => $t->id, 'number' => $t->number]);
    }

    public function file(string $conversation, string $attachment): StreamedResponse
    {
        $c = $this->find($conversation);
        $a = preg_match('/^[0-9a-z]{26}$/', $attachment) ? TicketAttachment::query()->whereKey($attachment)->whereIn('chat_message_id', DB::table('chat_messages')->where('conversation_id', $c->id)->select('id'))->first() : null;

        return $this->vault->download($a ?? throw ApiException::make('attachment.not_found', 'File not found.', 404));
    }

    private function find(string $id): ChatConversation
    {
        return preg_match('/^[0-9a-z]{26}$/', $id) ? (ChatConversation::query()->find($id) ?? throw ApiException::make('chat.not_found', 'Conversation not found.', 404)) : throw ApiException::make('chat.not_found', 'Conversation not found.', 404);
    }
}

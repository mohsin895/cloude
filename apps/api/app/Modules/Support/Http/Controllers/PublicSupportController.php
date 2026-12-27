<?php

declare(strict_types=1);

namespace App\Modules\Support\Http\Controllers;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\Companies\Models\OrganizationMember;
use App\Modules\Identity\Models\User;
use App\Modules\Support\Models\ChatConversation;
use App\Modules\Support\Models\TicketAttachment;
use App\Modules\Support\Models\TicketSurvey;
use App\Modules\Support\Services\AttachmentVault;
use App\Modules\Support\Services\ChatService;
use App\Modules\Support\Services\SpamGuard;
use App\Modules\Support\Services\TicketService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Support for visitors and for signed-in customers using the public site: the contact (offline) form, the chat
 * widget and survey links. Called by the Next.js server with the site key. A signed-in customer's bearer token, when
 * present, binds their identity; a visitor is an unverified name and e-mail address.
 */
final class PublicSupportController
{
    public function __construct(private readonly TicketService $tickets, private readonly ChatService $chat, private readonly SpamGuard $spam, private readonly AttachmentVault $vault) {}

    public function options(Request $request): JsonResponse
    {
        $depts = DB::table('support_departments')->where('active', true)->orderBy('sort')->get(['id', 'slug', 'name']);
        $cats = DB::table('support_categories')->where('active', true)->orderBy('sort')->get(['id', 'department_id', 'slug', 'name']);
        $dept = $request->query('department');
        $deptId = $dept ? $depts->firstWhere('slug', $dept)?->id : null;

        return ApiResponse::ok([
            'departments' => $depts->map(fn ($d) => ['id' => $d->id, 'slug' => $d->slug, 'name' => $d->name]),
            'categories' => $cats->map(fn ($c) => ['id' => $c->id, 'department_id' => $c->department_id, 'slug' => $c->slug, 'name' => $c->name]),
            'chat' => ['enabled' => (bool) config('nelsis.support.chat.enabled'), 'online' => $this->chat->availability($deptId)['online']],
            'form_token' => $this->spam->issueFormToken(),
        ]);
    }

    /** The offline form: a ticket from someone who is not in the portal (or a customer on the public site). */
    public function message(Request $request): JsonResponse
    {
        $user = $this->actor($request);
        $d = $request->validate([
            'name' => [$user ? 'sometimes' : 'required', 'nullable', 'string', 'min:2', 'max:120'], 'email' => [$user ? 'sometimes' : 'required', 'nullable', 'email:rfc', 'max:320'],
            'department_id' => ['required', 'string', 'exists:support_departments,id'], 'category_id' => ['sometimes', 'nullable', 'string', 'exists:support_categories,id'],
            'subject' => ['required', 'string', 'min:4', 'max:200'], 'message' => ['required', 'string', 'min:10', 'max:10000'],
            'website' => ['sometimes', 'nullable', 'string', 'max:200'], 'form_token' => ['sometimes', 'nullable', 'string', 'max:200'],
            'files' => ['sometimes', 'array', 'max:5'], 'files.*' => ['file'],
        ]);
        $email = $user->email ?? $d['email'];
        $this->spam->limit('offline', (string) $request->ip(), $email, $user?->id);
        $assessment = $this->spam->assess('offline', $d['subject']."\n".$d['message'], (string) $request->ip(), ['email' => $email, 'honeypot' => $d['website'] ?? null, 'form_token' => $d['form_token'] ?? null, 'user_id' => $user?->id]);
        $this->spam->enforce($assessment);

        $this->tickets->open([
            'subject' => $d['subject'], 'message' => $d['message'], 'department_id' => $d['department_id'], 'category_id' => $d['category_id'] ?? null,
            'channel' => 'web_form', 'organization_id' => $this->organizationOf($user, $request->input('organization_id')),
            'requester_name' => $user ? null : $d['name'], 'requester_email' => $user ? null : $d['email'], 'spam' => $assessment,
        ], $user, $user ? (array) $request->file('files', []) : []);

        // Same answer whether or not the message was held as spam.
        return ApiResponse::created(['received' => true]);
    }

    public function survey(string $token): JsonResponse
    {
        $s = $this->tickets->surveyByToken($token) ?? throw ApiException::make('survey.not_found', 'Survey not found.', 404);

        return ApiResponse::ok($s);
    }

    public function submitSurvey(Request $request, string $token): JsonResponse
    {
        $d = $request->validate(['rating' => ['required', 'integer', 'between:1,5'], 'comment' => ['sometimes', 'nullable', 'string', 'max:2000']]);
        $s = TicketSurvey::query()->where('token_hash', hash('sha256', $token))->first() ?? throw ApiException::make('survey.not_found', 'Survey not found.', 404);
        $this->tickets->submitSurvey($s, (int) $d['rating'], $d['comment'] ?? null);

        return ApiResponse::ok(['thanks' => true]);
    }

    // ---- chat ------------------------------------------------------------------------------------

    public function chatStart(Request $request): JsonResponse
    {
        $user = $this->actor($request);
        $d = $request->validate([
            'name' => [$user ? 'sometimes' : 'required', 'nullable', 'string', 'min:2', 'max:120'], 'email' => ['sometimes', 'nullable', 'email:rfc', 'max:320'],
            'department_id' => ['required', 'string', 'exists:support_departments,id'], 'topic' => ['sometimes', 'nullable', 'string', 'max:200'],
            'message' => ['required', 'string', 'min:2', 'max:4000'], 'website' => ['sometimes', 'nullable', 'string', 'max:200'], 'form_token' => ['sometimes', 'nullable', 'string', 'max:200'],
        ]);
        $r = $this->chat->start($d + ['name' => $user->name ?? ($d['name'] ?? 'Visitor'), 'honeypot' => $d['website'] ?? null], $user, $this->organizationOf($user, $request->input('organization_id')), (string) $request->ip(), (string) $request->userAgent());

        return ApiResponse::created(['id' => $r['conversation']->id, 'token' => $r['token']] + $this->chat->view($r['conversation'], 0, false));
    }

    public function chatView(Request $request, string $conversation): JsonResponse
    {
        $c = $this->conversation($request, $conversation);

        return ApiResponse::ok($this->chat->view($c, (int) $request->query('after', 0), false));
    }

    public function chatSend(Request $request, string $conversation): JsonResponse
    {
        $c = $this->conversation($request, $conversation);
        $d = $request->validate(['body' => ['sometimes', 'nullable', 'string', 'max:4000'], 'files' => ['sometimes', 'array', 'max:3'], 'files.*' => ['file']]);
        $this->chat->post($c, 'customer', null, (string) ($d['body'] ?? ''), (array) $request->file('files', []));

        return ApiResponse::created($this->chat->view($c->refresh(), (int) $request->query('after', 0), false));
    }

    public function chatEnd(Request $request, string $conversation): JsonResponse
    {
        $this->chat->end($this->conversation($request, $conversation), 'customer');

        return ApiResponse::ok(['ended' => true]);
    }

    public function chatRate(Request $request, string $conversation): JsonResponse
    {
        $d = $request->validate(['rating' => ['required', 'integer', 'between:1,5']]);
        $this->chat->rate($this->conversation($request, $conversation), (int) $d['rating']);

        return ApiResponse::ok(['thanks' => true]);
    }

    public function chatFile(Request $request, string $conversation, string $attachment): StreamedResponse
    {
        $c = $this->conversation($request, $conversation);
        $a = TicketAttachment::query()->whereKey($attachment)->whereIn('chat_message_id', DB::table('chat_messages')->where('conversation_id', $c->id)->select('id'))->first()
            ?? throw ApiException::make('attachment.not_found', 'File not found.', 404);

        return $this->vault->download($a);
    }

    // ---- helpers ---------------------------------------------------------------------------------

    private function conversation(Request $request, string $id): ChatConversation
    {
        return $this->chat->findByToken($id, (string) $request->headers->get('X-Chat-Token', ''));
    }

    private function actor(Request $request): ?User
    {
        $u = $request->user('sanctum');

        return $u instanceof User ? $u : null;
    }

    private function organizationOf(?User $user, mixed $orgId): ?string
    {
        if (! $user || ! is_string($orgId) || $orgId === '') {
            return null;
        }

        return OrganizationMember::query()->where(['user_id' => $user->id, 'organization_id' => $orgId])->exists() ? $orgId : null;
    }
}

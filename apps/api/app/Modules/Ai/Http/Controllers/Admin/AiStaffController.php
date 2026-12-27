<?php

declare(strict_types=1);

namespace App\Modules\Ai\Http\Controllers\Admin;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\Ai\Services\ActionExecutor;
use App\Modules\Ai\Services\AiContext;
use App\Modules\Ai\Services\Analytics\AnomalyDetector;
use App\Modules\Ai\Services\Analytics\ResourceForecaster;
use App\Modules\Ai\Services\Copilot;
use App\Modules\Ai\Services\InsightService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Staff-facing AI: admin and infrastructure assistants, insights, classification, and the approval queue. */
final class AiStaffController
{
    public function __construct(private readonly Copilot $copilot, private readonly InsightService $insights, private readonly ActionExecutor $executor) {}

    private function ctx(Request $request, string $audience = 'admin'): AiContext
    {
        return AiContext::staff($request->user(), $audience, $request->ip());
    }

    public function status(Request $request): JsonResponse
    {
        return ApiResponse::ok(['admin' => $this->copilot->availability('admin'), 'infra' => $this->copilot->availability('infra'), 'insight_kinds' => array_keys(InsightService::KINDS)]);
    }

    public function chat(Request $request): JsonResponse
    {
        $d = $request->validate(['message' => ['required', 'string', 'max:'.Copilot::MAX_INPUT_CHARS], 'conversation_id' => ['sometimes', 'nullable', 'regex:/^[0-9a-z]{26}$/'], 'audience' => ['sometimes', Rule::in(['admin', 'infra'])]]);

        return ApiResponse::ok($this->copilot->converse($this->ctx($request, $d['audience'] ?? 'admin'), $d['conversation_id'] ?? null, $d['message']));
    }

    public function insight(Request $request): JsonResponse
    {
        $d = $request->validate(['kind' => ['required', Rule::in(array_keys(InsightService::KINDS))], 'narrate' => ['sometimes', 'boolean']]);

        return ApiResponse::ok($this->insights->generate($d['kind'], $this->ctx($request), (bool) ($d['narrate'] ?? true)));
    }

    public function insightHistory(Request $request): JsonResponse
    {
        return ApiResponse::ok(DB::table('ai_insights')->orderByDesc('created_at')->limit(30)->get(['id', 'kind', 'summary', 'model_name', 'created_at']));
    }

    public function classify(Request $request, string $ticket): JsonResponse
    {
        return ApiResponse::ok($this->insights->classifyTicket($ticket, $this->ctx($request)));
    }

    public function explainLog(Request $request): JsonResponse
    {
        $d = $request->validate(['excerpt' => ['required', 'string', 'min:10', 'max:6000']]);

        return ApiResponse::ok($this->insights->explainLog($d['excerpt'], $this->ctx($request, 'infra')));
    }

    public function anomalies(Request $request, string $server): JsonResponse
    {
        abort_unless(DB::table('servers')->where('id', $server)->exists(), 404);

        return ApiResponse::ok(app(AnomalyDetector::class)->forServer($server, (int) $request->integer('hours', 6)));
    }

    public function forecast(Request $request, string $server): JsonResponse
    {
        abort_unless(DB::table('servers')->where('id', $server)->exists(), 404);
        $d = $request->validate(['metric' => ['required', 'in:disk,memory,cpu'], 'horizon_days' => ['sometimes', 'integer', 'between:1,90']]);

        return ApiResponse::ok(app(ResourceForecaster::class)->forecast($server, $d['metric'], (int) ($d['horizon_days'] ?? 30)));
    }

    /** The approval queue: proposals waiting for a decision, and recent decisions. */
    public function proposals(Request $request): JsonResponse
    {
        $rows = DB::table('ai_tool_calls as t')->leftJoin('ai_messages as m', 'm.id', '=', 't.ai_message_id')->leftJoin('ai_conversations as c', 'c.id', '=', 'm.ai_conversation_id')->where('t.risk', 'proposal')->where('c.audience', '!=', 'customer')
            ->orderByRaw("(t.status = 'proposed') desc")->orderByDesc('t.created_at')->limit(50)->get(['t.id', 't.action', 't.status', 't.result', 't.expires_at', 't.decision_note', 't.error_code', 't.created_at', 't.executed_at']);

        return ApiResponse::ok($rows->map(function ($r) {
            $res = json_decode((string) $r->result, true) ?: [];
            $policy = DB::table('ai_execution_policies')->where('action', $r->action)->first();

            return ['id' => $r->id, 'action' => $r->action, 'status' => $r->status, 'summary' => $res['summary'] ?? $r->action, 'params' => $res['params'] ?? null, 'outcome' => $res['outcome'] ?? null, 'expires_at' => $r->expires_at, 'executed_at' => $r->executed_at,
                'decision_note' => $r->decision_note, 'error_code' => $r->error_code, 'created_at' => $r->created_at, 'policy_enabled' => (bool) ($policy->enabled ?? false)];
        })->all());
    }

    public function approve(Request $request, string $proposal): JsonResponse
    {
        return ApiResponse::ok($this->executor->decide($proposal, $this->ctx($request), true, $request->validate(['note' => ['sometimes', 'nullable', 'string', 'max:300']])['note'] ?? null));
    }

    public function reject(Request $request, string $proposal): JsonResponse
    {
        return ApiResponse::ok($this->executor->decide($proposal, $this->ctx($request), false, $request->validate(['note' => ['sometimes', 'nullable', 'string', 'max:300']])['note'] ?? null));
    }

    public function conversation(Request $request, string $conversation): JsonResponse
    {
        $c = DB::table('ai_conversations')->where('id', $conversation)->where('staff_user_id', $request->user()->getKey())->first() ?? throw ApiException::make('ai.conversation_not_found', 'Conversation not found.', 404);
        $messages = DB::table('ai_messages')->where('ai_conversation_id', $c->id)->whereIn('role', ['user', 'assistant'])->where('content', '!=', '')->orderBy('created_at')->orderBy('id')->get(['id', 'role', 'content', 'created_at']);
        $ids = DB::table('ai_tool_calls as t')->join('ai_messages as m', 'm.id', '=', 't.ai_message_id')->where('m.ai_conversation_id', $c->id)->where('t.risk', 'proposal')->pluck('t.id')->all();

        return ApiResponse::ok(['id' => $c->id, 'title' => $c->title, 'messages' => $messages, 'proposals' => $this->copilot->proposalCards($ids)]);
    }
}

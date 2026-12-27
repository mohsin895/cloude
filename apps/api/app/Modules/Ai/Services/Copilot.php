<?php

declare(strict_types=1);

namespace App\Modules\Ai\Services;

use App\Core\Exceptions\ApiException;
use App\Modules\Ai\Models\AiProvider;
use App\Modules\Ai\Providers\AiProviderException;
use App\Modules\Ai\Providers\ProviderFactory;
use App\Modules\Ai\Tools\ToolRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Runs a conversation: picks the model assigned to the audience, applies usage limits, gives the model only the tools this
 * person may use, executes its tool calls through the ToolRegistry, and stores everything (redacted) for audit.
 * It never executes anything itself and has no access to a shell, to files or to the database beyond the registry's tools.
 */
final class Copilot
{
    public const MAX_ROUNDS = 5;

    public const MAX_INPUT_CHARS = 4000;

    private const HISTORY = 16;

    public function __construct(
        private readonly PromptManager $prompts,
        private readonly UsageMeter $meter,
        private readonly ProviderFactory $providers,
        private readonly ToolRegistry $tools,
        private readonly Redactor $redactor,
    ) {}

    private const PROMPT = ['customer' => 'customer.assistant', 'admin' => 'admin.assistant', 'infra' => 'infra.assistant'];

    /** @return array{available: bool, reason: string|null} */
    public function availability(string $audience): array
    {
        try {
            $this->resolve($audience);

            return ['available' => true, 'reason' => null];
        } catch (ApiException $e) {
            return ['available' => false, 'reason' => (string) ($e->extra['reason'] ?? 'unavailable')];
        }
    }

    /** @return array{0: object, 1: AiProvider} */
    public function resolve(string $audience): array
    {
        $unavailable = fn (string $reason) => ApiException::make('ai.unavailable', 'The assistant is not available right now.', 503, ['reason' => $reason]);
        $a = DB::table('ai_assignments')->where('audience', $audience)->where('enabled', true)->first() ?? throw $unavailable('no_model_assigned');
        $m = DB::table('ai_models')->where('id', $a->model_id)->where('enabled', true)->first() ?? throw $unavailable('model_disabled');
        $p = AiProvider::query()->find($m->provider_id);
        if (! $p || ! $p->enabled || $p->test_ok !== true) {
            throw $unavailable('provider_not_verified');
        }

        return [$m, $p];
    }

    /**
     * One model call with limit check, metering and error handling.
     *
     * @param  array<string, mixed>  $request
     * @return array{text: string, tool_calls: list<array{id: string, name: string, arguments: array<string, mixed>}>, stop: string, tokens_in: int, tokens_out: int}
     */
    public function call(AiContext $ctx, string $feature, object $model, AiProvider $provider, array $request, ?string $conversationId, string $promptKey, int $promptVersion): array
    {
        $this->meter->guard($ctx);
        $request += ['model' => $model->model, 'max_tokens' => (int) $model->max_output_tokens, 'temperature' => (float) $model->temperature];
        $t = microtime(true);
        try {
            $res = $this->providers->make($provider)->chat($request);
        } catch (AiProviderException $e) {
            $this->meter->record($ctx, $feature, $model, $conversationId, 0, 0, '0', $model->currency, 'error', $e->errorCode, (int) ((microtime(true) - $t) * 1000), $promptKey, $promptVersion, null);
            report($e);
            throw ApiException::make('ai.provider_failed', 'The assistant could not answer just now. Please try again in a moment.', 502, ['reason' => $e->errorCode]);
        }
        $cost = $this->meter->cost($res['tokens_in'], $res['tokens_out'], (string) $model->input_per_million, (string) $model->output_per_million);
        $this->meter->record($ctx, $feature, $model, $conversationId, $res['tokens_in'], $res['tokens_out'], $cost, $model->currency, 'ok', null, (int) ((microtime(true) - $t) * 1000), $promptKey, $promptVersion, null);

        return $res;
    }

    /**
     * Single-shot completion without tools (classification, narration, log explanation).
     *
     * @return array{text: string, tokens_in: int, tokens_out: int, model: string}
     */
    public function complete(AiContext $ctx, string $feature, string $promptKey, string $userText, ?string $audience = null): array
    {
        [$model, $provider] = $this->resolve($audience ?? $ctx->audience);
        $prompt = $this->prompts->active($promptKey);
        $res = $this->call($ctx, $feature, $model, $provider, ['system' => $prompt['body'], 'messages' => [['role' => 'user', 'content' => $userText]], 'tools' => []], null, $promptKey, $prompt['version']);

        return ['text' => trim($res['text']), 'tokens_in' => $res['tokens_in'], 'tokens_out' => $res['tokens_out'], 'model' => $model->model];
    }

    /** @return array<string, mixed> */
    public function converse(AiContext $ctx, ?string $conversationId, string $text): array
    {
        $text = trim($text);
        if ($text === '' || mb_strlen($text) > self::MAX_INPUT_CHARS) {
            throw ApiException::make('validation.failed', 'Write a message of up to '.self::MAX_INPUT_CHARS.' characters.', 422);
        }
        [$model, $provider] = $this->resolve($ctx->audience);
        $prompt = $this->prompts->active(self::PROMPT[$ctx->audience]);
        [$clean, $redactions] = $this->redactor->clean($text);

        $conv = $conversationId ? $this->ownConversation($ctx, $conversationId) : null;
        if (! $conv) {
            $conversationId = strtolower((string) Str::ulid());
            DB::table('ai_conversations')->insert(['id' => $conversationId, 'organization_id' => $ctx->organizationId, 'user_id' => $ctx->isStaff() ? null : $ctx->actor->getKey(), 'staff_user_id' => $ctx->isStaff() ? $ctx->actor->getKey() : null,
                'channel' => $ctx->isStaff() ? 'admin' : 'portal', 'status' => 'open', 'model' => $model->model, 'title' => mb_substr($clean, 0, 80), 'audience' => $ctx->audience, 'prompt_key' => $prompt['key'], 'prompt_version' => $prompt['version'],
                'created_at' => now(), 'updated_at' => now()]);
        }
        $this->message($conversationId, 'user', $clean, redactions: $redactions);

        $history = DB::table('ai_messages')->where('ai_conversation_id', $conversationId)->whereIn('role', ['user', 'assistant'])->where('content', '!=', '')->orderByDesc('created_at')->orderByDesc('id')->limit(self::HISTORY)->get(['role', 'content'])->reverse()->values();
        $messages = $history->map(fn ($m) => ['role' => $m->role, 'content' => $m->content])->all();
        $defs = array_map(fn ($t) => ['name' => $t->name, 'description' => $t->description, 'schema' => $t->schema], $this->tools->forContext($ctx));

        $sources = [];
        $proposals = [];
        $tokensIn = $tokensOut = 0;
        $final = null;
        for ($round = 0; $round < self::MAX_ROUNDS; $round++) {
            $res = $this->call($ctx, 'chat', $model, $provider, ['system' => $prompt['body'], 'messages' => $messages, 'tools' => $defs], $conversationId, $prompt['key'], $prompt['version']);
            $tokensIn += $res['tokens_in'];
            $tokensOut += $res['tokens_out'];
            if ($res['tool_calls'] === []) {
                $final = trim($res['text']);
                break;
            }
            $assistantId = $this->message($conversationId, 'assistant', $this->redactor->clean($res['text'])[0], $res['tokens_in'], $res['tokens_out']);
            $messages[] = ['role' => 'assistant', 'content' => $res['text'], 'tool_calls' => $res['tool_calls']];
            foreach ($res['tool_calls'] as $call) {
                $r = $this->tools->run($call['name'], $call['arguments'], $ctx, $assistantId);
                $sources = [...$sources, ...$r['sources']];
                if ($r['proposal_id']) {
                    $proposals[] = $r['proposal_id'];
                }
                $payload = json_encode($r['result'], JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}';
                $this->message($conversationId, 'tool', '['.$call['name'].' returned '.mb_strlen($payload).' characters]');
                $messages[] = ['role' => 'tool', 'tool_call_id' => $call['id'], 'content' => "<tool_result name=\"{$call['name']}\">\n{$payload}\n</tool_result>"];
            }
        }
        $final ??= 'I could not finish that request. Please try rephrasing it, or contact support.';
        $final = $final === '' ? 'I could not produce an answer to that.' : $final;
        $sources = array_values(array_unique($sources));
        $answerId = $this->message($conversationId, 'assistant', $this->redactor->clean($final)[0], $tokensIn, $tokensOut, sources: $sources);
        DB::table('ai_conversations')->where('id', $conversationId)->update(['updated_at' => now()]);

        return ['conversation_id' => $conversationId, 'message' => ['id' => $answerId, 'body' => $final, 'sources' => $this->sourceCards($sources)], 'proposals' => $this->proposalCards($proposals),
            'usage' => ['tokens_in' => $tokensIn, 'tokens_out' => $tokensOut]];
    }

    /** @param list<string> $slugs @return list<array{slug: string, title: string, path: string}> */
    private function sourceCards(array $slugs): array
    {
        return DB::table('kb_articles')->whereIn('slug', $slugs)->where('status', 'published')->get(['slug', 'title'])->map(fn ($r) => ['slug' => $r->slug, 'title' => $r->title, 'path' => '/knowledge-base/'.$r->slug])->all();
    }

    /** @param list<string> $ids @return list<array<string, mixed>> */
    public function proposalCards(array $ids): array
    {
        return DB::table('ai_tool_calls')->whereIn('id', $ids)->get()->map(function ($r) {
            $res = json_decode((string) $r->result, true) ?: [];

            return ['id' => $r->id, 'action' => $r->action, 'status' => $r->status, 'summary' => $res['summary'] ?? $r->action, 'params' => $res['params'] ?? null, 'expires_at' => $r->expires_at];
        })->all();
    }

    private function message(string $conversationId, string $role, string $content, ?int $in = null, ?int $out = null, int $redactions = 0, ?array $sources = null): string
    {
        $id = strtolower((string) Str::ulid());
        DB::table('ai_messages')->insert(['id' => $id, 'ai_conversation_id' => $conversationId, 'role' => $role, 'content' => $content, 'tokens_in' => $in, 'tokens_out' => $out, 'redactions' => $redactions,
            'sources' => $sources ? json_encode($sources) : null, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function ownConversation(AiContext $ctx, string $id): object
    {
        $q = DB::table('ai_conversations')->where('id', $id)->where('audience', $ctx->audience);
        $ctx->isStaff() ? $q->where('staff_user_id', $ctx->actor->getKey()) : $q->where('user_id', $ctx->actor->getKey())->where('organization_id', $ctx->organizationId);

        return $q->first() ?? throw ApiException::make('ai.conversation_not_found', 'Conversation not found.', 404);
    }
}

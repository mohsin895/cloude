<?php

declare(strict_types=1);

namespace App\Modules\Ai\Http\Controllers\Admin;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\Ai\Models\AiProvider;
use App\Modules\Ai\Providers\AiProviderException;
use App\Modules\Ai\Providers\ProviderFactory;
use App\Modules\Ai\Services\PromptManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** AI configuration: providers (write-only credentials), models and prices, assignments, prompts, limits, execution policies, usage and audit. Needs ai.manage / ai.view. */
final class AiConfigController
{
    public function __construct(private readonly AuditLogger $audit, private readonly PromptManager $prompts, private readonly ProviderFactory $factory) {}

    public function show(): JsonResponse
    {
        return ApiResponse::ok([
            'providers' => AiProvider::query()->orderBy('label')->get()->map(fn (AiProvider $p) => ['id' => $p->id, 'slug' => $p->slug, 'label' => $p->label, 'kind' => $p->kind, 'base_url' => $p->base_url, 'has_credentials' => ! empty($p->credentials), 'enabled' => $p->enabled,
                'tested_at' => $p->tested_at?->toIso8601String(), 'test_ok' => $p->test_ok, 'test_note' => $p->test_note])->all(),
            'models' => DB::table('ai_models')->orderBy('label')->get(['id', 'provider_id', 'model', 'label', 'currency', 'input_per_million', 'output_per_million', 'max_output_tokens', 'context_tokens', 'temperature', 'enabled']),
            'assignments' => DB::table('ai_assignments')->get(['audience', 'model_id', 'enabled']),
            'limits' => DB::table('ai_limits')->orderBy('scope')->orderBy('period')->get(['id', 'scope', 'scope_key', 'period', 'max_requests', 'max_tokens', 'max_cost']),
            'policies' => DB::table('ai_execution_policies')->orderBy('action')->get(['action', 'enabled', 'approver', 'staff_permission', 'max_per_day']),
            'prompt_keys' => PromptManager::keys(),
            'provider_kinds' => app()->isProduction() ? ['anthropic', 'openai_compatible'] : ['anthropic', 'openai_compatible', 'scripted'],
        ]);
    }

    public function saveProvider(Request $request, ?string $provider = null): JsonResponse
    {
        $d = $request->validate([
            'slug' => ['required', 'regex:/^[a-z0-9-]{2,40}$/', Rule::unique('ai_providers', 'slug')->ignore($provider)], 'label' => ['required', 'string', 'max:120'],
            'kind' => ['required', Rule::in(app()->isProduction() ? ['anthropic', 'openai_compatible'] : ['anthropic', 'openai_compatible', 'scripted'])],
            'base_url' => ['sometimes', 'nullable', 'url:https', 'max:300'], 'api_key' => ['sometimes', 'nullable', 'string', 'min:8', 'max:400'],
        ]);
        $p = $provider ? AiProvider::query()->findOrFail($provider) : new AiProvider;
        $changedAccess = ! $p->exists || ($p->base_url !== ($d['base_url'] ?? null)) || ! empty($d['api_key']) || $p->kind !== $d['kind'];
        $p->fill(['slug' => $d['slug'], 'label' => $d['label'], 'kind' => $d['kind'], 'base_url' => $d['base_url'] ?? null]);
        if (! empty($d['api_key'])) {
            $p->credentials = ['api_key' => $d['api_key']];
        }
        if ($changedAccess) {
            // New access details have never been proven: the provider stays unusable until a real test call succeeds.
            $p->fill(['enabled' => false, 'test_ok' => null, 'tested_at' => null, 'test_note' => null]);
        }
        $p->save();
        $this->audit->record($provider ? 'ai.provider_updated' : 'ai.provider_created', $p, null, ['slug' => $p->slug, 'kind' => $p->kind, 'credentials_changed' => ! empty($d['api_key'])], [], $request->user());

        return ApiResponse::ok(['id' => $p->id]);
    }

    /** Makes one real, tiny call with the provider's first model. A provider can only be enabled after this passes. */
    public function testProvider(Request $request, string $provider): JsonResponse
    {
        $p = AiProvider::query()->findOrFail($provider);
        $model = DB::table('ai_models')->where('provider_id', $p->id)->orderBy('created_at')->first() ?? throw ApiException::make('ai.no_model', 'Add a model for this provider first.', 422);
        $ok = false;
        $note = null;
        try {
            $r = $this->factory->make($p)->chat(['system' => 'Reply with the single word OK.', 'messages' => [['role' => 'user', 'content' => 'ping']], 'tools' => [], 'model' => $model->model, 'max_tokens' => 16, 'temperature' => 0.0]);
            $ok = $r['text'] !== '' || $r['tokens_out'] > 0;
            $note = $ok ? 'Call succeeded ('.$r['tokens_in'].' tokens in, '.$r['tokens_out'].' out).' : 'The provider answered with an empty response.';
        } catch (AiProviderException $e) {
            $note = $e->errorCode.': '.mb_substr($e->getMessage(), 0, 200);
        }
        $p->fill(['test_ok' => $ok, 'tested_at' => now(), 'test_note' => $note])->save();
        $this->audit->record('ai.provider_tested', $p, null, ['ok' => $ok], [], $request->user());

        return ApiResponse::ok(['ok' => $ok, 'note' => $note]);
    }

    public function enableProvider(Request $request, string $provider): JsonResponse
    {
        $d = $request->validate(['enabled' => ['required', 'boolean']]);
        $p = AiProvider::query()->findOrFail($provider);
        if ($d['enabled'] && $p->test_ok !== true) {
            throw ApiException::make('ai.provider_untested', 'Run a successful connection test before enabling this provider.', 422);
        }
        $p->fill(['enabled' => $d['enabled']])->save();
        $this->audit->record($d['enabled'] ? 'ai.provider_enabled' : 'ai.provider_disabled', $p, null, null, [], $request->user());

        return ApiResponse::ok(['enabled' => $p->enabled]);
    }

    public function saveModel(Request $request, ?string $model = null): JsonResponse
    {
        $d = $request->validate([
            'provider_id' => ['required', Rule::exists('ai_providers', 'id')], 'model' => ['required', 'string', 'max:120'], 'label' => ['required', 'string', 'max:120'], 'currency' => ['required', 'regex:/^[A-Z]{3}$/'],
            'input_per_million' => ['required', 'decimal:0,6', 'min:0'], 'output_per_million' => ['required', 'decimal:0,6', 'min:0'], 'max_output_tokens' => ['required', 'integer', 'between:16,32000'],
            'context_tokens' => ['sometimes', 'nullable', 'integer', 'min:1000'], 'temperature' => ['required', 'numeric', 'between:0,1.5'], 'enabled' => ['sometimes', 'boolean'],
        ]);
        $row = $d + ['updated_at' => now()];
        if ($model) {
            abort_if(DB::table('ai_models')->where('id', $model)->update($row) === 0, 404);
            $id = $model;
        } else {
            $id = strtolower((string) Str::ulid());
            DB::table('ai_models')->insert($row + ['id' => $id, 'created_at' => now()]);
        }
        $this->audit->record('ai.model_saved', null, null, ['model_id' => $id, 'model' => $d['model'], 'currency' => $d['currency'], 'input_per_million' => $d['input_per_million'], 'output_per_million' => $d['output_per_million']], [], $request->user());

        return ApiResponse::ok(['id' => $id]);
    }

    public function assign(Request $request, string $audience): JsonResponse
    {
        abort_unless(in_array($audience, ['customer', 'admin', 'infra'], true), 404);
        $d = $request->validate(['model_id' => ['required', Rule::exists('ai_models', 'id')], 'enabled' => ['sometimes', 'boolean']]);
        DB::table('ai_assignments')->updateOrInsert(['audience' => $audience], ['model_id' => $d['model_id'], 'enabled' => $d['enabled'] ?? true, 'updated_at' => now(), 'created_at' => now()]);
        $this->audit->record('ai.assignment_saved', null, null, ['audience' => $audience, 'model_id' => $d['model_id'], 'enabled' => $d['enabled'] ?? true], [], $request->user());

        return ApiResponse::ok(['audience' => $audience]);
    }

    public function prompts(Request $request, string $key): JsonResponse
    {
        abort_unless(in_array($key, PromptManager::keys(), true), 404);
        $this->prompts->active($key);

        return ApiResponse::ok(DB::table('ai_prompts')->where('key', $key)->orderByDesc('version')->get(['id', 'key', 'version', 'title', 'body', 'status', 'created_at']));
    }

    public function addPrompt(Request $request, string $key): JsonResponse
    {
        abort_unless(in_array($key, PromptManager::keys(), true), 404);
        $d = $request->validate(['title' => ['required', 'string', 'max:160'], 'body' => ['required', 'string', 'min:40', 'max:8000']]);
        $id = $this->prompts->addDraft($key, $d['title'], $d['body'], $request->user()->getKey());
        $this->audit->record('ai.prompt_drafted', null, null, ['key' => $key, 'prompt_id' => $id], [], $request->user());

        return ApiResponse::created(['id' => $id]);
    }

    public function activatePrompt(Request $request, string $prompt): JsonResponse
    {
        $p = $this->prompts->activate($prompt);
        $this->audit->record('ai.prompt_activated', null, null, ['key' => $p->key, 'version' => $p->version], [], $request->user());

        return ApiResponse::ok(['key' => $p->key, 'version' => $p->version]);
    }

    public function saveLimit(Request $request): JsonResponse
    {
        $d = $request->validate([
            'scope' => ['required', Rule::in(['global', 'audience', 'organization', 'actor'])], 'scope_key' => ['nullable', 'string', 'max:40'], 'period' => ['required', Rule::in(['day', 'month'])],
            'max_requests' => ['nullable', 'integer', 'min:0'], 'max_tokens' => ['nullable', 'integer', 'min:0'], 'max_cost' => ['nullable', 'decimal:0,6', 'min:0'],
        ]);
        if ($d['scope'] === 'global') {
            $d['scope_key'] = '';
        } elseif (empty($d['scope_key'])) {
            throw ApiException::make('validation.failed', 'A scope key is required for this scope.', 422);
        }
        DB::table('ai_limits')->updateOrInsert(['scope' => $d['scope'], 'scope_key' => $d['scope_key'], 'period' => $d['period']], ['max_requests' => $d['max_requests'] ?? null, 'max_tokens' => $d['max_tokens'] ?? null, 'max_cost' => $d['max_cost'] ?? null, 'updated_at' => now(), 'created_at' => now(), 'id' => strtolower((string) Str::ulid())]);
        $this->audit->record('ai.limit_saved', null, null, $d, [], $request->user());

        return ApiResponse::ok(['saved' => true]);
    }

    public function deleteLimit(Request $request, string $limit): JsonResponse
    {
        DB::table('ai_limits')->where('id', $limit)->delete();
        $this->audit->record('ai.limit_deleted', null, null, ['limit_id' => $limit], [], $request->user());

        return ApiResponse::noContent();
    }

    public function savePolicy(Request $request, string $action): JsonResponse
    {
        abort_unless(DB::table('ai_execution_policies')->where('action', $action)->exists(), 404);
        $d = $request->validate(['enabled' => ['required', 'boolean'], 'max_per_day' => ['sometimes', 'integer', 'between:1,500']]);
        DB::table('ai_execution_policies')->where('action', $action)->update($d + ['updated_at' => now()]);
        $this->audit->record('ai.policy_saved', null, null, ['action' => $action] + $d, [], $request->user());

        return ApiResponse::ok(['action' => $action, 'enabled' => $d['enabled']]);
    }

    /** Usage and cost per day, feature and model; plus blocked and error counts. */
    public function usage(Request $request): JsonResponse
    {
        $days = max(1, min(90, $request->integer('days', 30)));
        $since = now()->subDays($days);
        $q = fn () => DB::table('ai_usage')->where('occurred_at', '>=', $since);

        return ApiResponse::ok([
            'days' => $days,
            'by_day' => $q()->selectRaw("date_trunc('day', occurred_at)::date as day, count(*) as requests, sum(tokens_in) as tokens_in, sum(tokens_out) as tokens_out, sum(cost)::text as cost")->where('status', 'ok')->groupByRaw("date_trunc('day', occurred_at)::date")->orderBy('day')->get(),
            'by_feature' => $q()->selectRaw('audience, feature, model_name, currency, count(*) as requests, sum(tokens_in) as tokens_in, sum(tokens_out) as tokens_out, sum(cost)::text as cost')->where('status', 'ok')->groupBy('audience', 'feature', 'model_name', 'currency')->orderByRaw('sum(cost) desc')->get(),
            'by_status' => $q()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status'),
            'top_organizations' => $q()->whereNotNull('organization_id')->where('status', 'ok')->selectRaw('organization_id, count(*) as requests, sum(tokens_in + tokens_out) as tokens, sum(cost)::text as cost')->groupBy('organization_id')->orderByRaw('sum(cost) desc')->limit(10)->get(),
        ]);
    }

    /** The audit trail of tool use: every tool call, who it ran for, whether it was a read or proposal, and its outcome. Arguments are shown, results are not stored for reads. */
    public function toolCalls(Request $request): JsonResponse
    {
        $rows = DB::table('ai_tool_calls as t')->leftJoin('ai_messages as m', 'm.id', '=', 't.ai_message_id')->leftJoin('ai_conversations as c', 'c.id', '=', 'm.ai_conversation_id')
            ->when($request->filled('status'), fn ($q) => $q->where('t.status', $request->string('status')))->when($request->filled('tool'), fn ($q) => $q->where('t.tool', $request->string('tool')))
            ->orderByDesc('t.created_at')->limit(100)->get(['t.id', 't.tool', 't.risk', 't.action', 't.status', 't.error_code', 't.duration_ms', 't.organization_id', 't.confirmed_by_type', 't.confirmed_at', 't.executed_at', 't.created_at', 'c.audience', 'c.id as conversation_id']);

        return ApiResponse::ok($rows);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Ai\Tools;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\ApiException;
use App\Modules\Ai\Services\AiContext;
use App\Modules\Ai\Services\Redactor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * The only place a model's tool request becomes an action. It offers the model just the tools this person may use, validates
 * every argument, runs read tools, turns "proposal" tools into a stored proposal that a human must approve (nothing else
 * happens), caps and cleans every result, and writes one audit row per call. There is no tool that runs a command.
 */
final class ToolRegistry
{
    private const MAX_RESULT_CHARS = 7000;

    /** @var array<string, AiTool>|null */
    private ?array $tools = null;

    public function __construct(private readonly Redactor $redactor, private readonly AuditLogger $audit) {}

    /** @return array<string, AiTool> */
    public function all(): array
    {
        return $this->tools ??= collect([...CustomerTools::all(), ...StaffTools::all(), ...InfraTools::all()])->keyBy(fn (AiTool $t) => $t->name)->all();
    }

    /** @return list<AiTool> */
    public function forContext(AiContext $ctx): array
    {
        return array_values(array_filter($this->all(), fn (AiTool $t) => $t->allowedFor($ctx)));
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array{result: array<string, mixed>, proposal_id: string|null, sources: list<string>}
     */
    public function run(string $name, array $args, AiContext $ctx, string $messageId): array
    {
        $tool = $this->all()[$name] ?? null;
        $started = microtime(true);
        $row = ['id' => strtolower((string) Str::ulid()), 'ai_message_id' => $messageId, 'tool' => mb_substr($name, 0, 80), 'organization_id' => $ctx->organizationId, 'created_at' => now(), 'updated_at' => now()];
        $argsJson = json_encode($this->redactor->cleanTree($args, true), JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}';

        $fail = function (string $code, string $message) use ($row, $argsJson, $started): array {
            DB::table('ai_tool_calls')->insert($row + ['arguments' => $argsJson, 'result' => json_encode(['error' => $code]), 'status' => 'rejected', 'requires_confirmation' => false, 'error_code' => $code,
                'risk' => 'read', 'duration_ms' => (int) ((microtime(true) - $started) * 1000)]);

            return ['result' => ['error' => $code, 'message' => $message], 'proposal_id' => null, 'sources' => []];
        };
        if (! $tool || ! $tool->allowedFor($ctx)) {
            return $fail('tool_not_available', "The tool '{$name}' is not available.");
        }
        $v = Validator::make($args, $tool->rules);
        if ($v->fails()) {
            return $fail('invalid_arguments', 'Invalid arguments: '.implode('; ', $v->errors()->all()));
        }
        $clean = $v->validated();
        try {
            $out = ($tool->handler)($clean, $ctx);
        } catch (ApiException|HttpExceptionInterface $e) {
            return $fail('tool_refused', $e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return $fail('tool_failed', 'The tool failed.');
        }
        $sources = array_values(array_filter((array) ($out['_sources'] ?? [])));
        unset($out['_sources']);

        if ($tool->risk === 'proposal') {
            $out = $this->redactor->cleanTree($out); // secrets never reach a stored proposal or the ticket made from it
            $id = $row['id'];
            DB::table('ai_tool_calls')->insert($row + ['arguments' => json_encode($this->redactor->cleanTree($clean, true), JSON_THROW_ON_ERROR), 'result' => json_encode($out, JSON_THROW_ON_ERROR), 'status' => 'proposed', 'requires_confirmation' => true,
                'risk' => 'proposal', 'action' => $tool->action, 'expires_at' => now()->addHours($ctx->isStaff() ? 72 : 24), 'duration_ms' => (int) ((microtime(true) - $started) * 1000)]);
            $this->audit->record('ai.proposal_created', null, null, null, ['tool_call_id' => $id, 'action' => $tool->action, 'audience' => $ctx->audience, 'actor' => $ctx->actorType().':'.$ctx->actor->getKey()], $ctx->actor);

            return ['result' => ['status' => 'proposal_created_awaiting_human_approval', 'summary' => $out['summary'] ?? null, 'note' => 'Nothing has been done. A person must review and approve this proposal.'], 'proposal_id' => $id, 'sources' => []];
        }

        $clean = $this->redactor->cleanTree($out, true);
        $json = json_encode($clean, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE) ?: '{}';
        $truncated = false;
        if (mb_strlen($json) > self::MAX_RESULT_CHARS) {
            $json = mb_substr($json, 0, self::MAX_RESULT_CHARS).'… [truncated]';
            $truncated = true;
        }
        DB::table('ai_tool_calls')->insert($row + ['arguments' => $argsJson, 'result' => json_encode(['chars' => mb_strlen($json), 'truncated' => $truncated, 'keys' => array_keys($clean)]), 'status' => 'executed', 'requires_confirmation' => false,
            'risk' => 'read', 'duration_ms' => (int) ((microtime(true) - $started) * 1000)]);

        return ['result' => ['data' => $json, 'truncated' => $truncated], 'proposal_id' => null, 'sources' => $sources];
    }
}

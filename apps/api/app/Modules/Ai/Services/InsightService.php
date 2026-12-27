<?php

declare(strict_types=1);

namespace App\Modules\Ai\Services;

use App\Core\Exceptions\ApiException;
use App\Modules\Ai\Tools\AiTool;
use App\Modules\Ai\Tools\ToolRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Staff insights: the figures always come from deterministic code (the same tools the assistant uses); the model only narrates them,
 * and only when one is assigned. Without a model the metrics are still returned, honestly marked as not narrated.
 */
final class InsightService
{
    /** insight kind → [tool, tool arguments] */
    public const KINDS = [
        'sales' => ['sales_insights', []], 'churn' => ['churn_risk', ['limit' => 10]], 'tickets' => ['ticket_queue_stats', []], 'infra_alerts' => ['infra_alerts', []],
        'security' => ['security_summary', []], 'cost' => ['cost_analysis', []], 'capacity' => ['capacity_report', []],
    ];

    public function __construct(private readonly ToolRegistry $tools, private readonly Copilot $copilot, private readonly Redactor $redactor) {}

    /** @return array<string, mixed> */
    public function generate(string $kind, AiContext $ctx, bool $narrate = true): array
    {
        [$toolName, $args] = self::KINDS[$kind] ?? throw ApiException::make('validation.failed', 'Unknown insight kind.', 422);
        /** @var AiTool $tool */
        $tool = collect($this->tools->all())->first(fn (AiTool $t) => $t->name === $toolName);
        if (! $tool->allowedFor($ctx)) {
            throw ApiException::make('forbidden', 'You are not allowed to view this insight.', 403);
        }
        $metrics = $this->redactor->cleanTree(($tool->handler)($args, $ctx));
        $summary = null;
        $model = null;
        if ($narrate) {
            try {
                $r = $this->copilot->complete($ctx, 'insight', 'insight.narrate', "Insight: {$kind}\n<metrics>\n".mb_substr((string) json_encode($metrics), 0, 12000)."\n</metrics>");
                $summary = $r['text'];
                $model = $r['model'];
            } catch (ApiException $e) {
                if (! in_array($e->errorCode, ['ai.unavailable', 'ai.limit_reached', 'ai.provider_failed'], true)) {
                    throw $e;
                }
            }
        }
        $id = strtolower((string) Str::ulid());
        DB::table('ai_insights')->insert(['id' => $id, 'kind' => $kind, 'audience' => $ctx->audience, 'scope' => null, 'metrics' => json_encode($metrics), 'summary' => $summary, 'model_name' => $model, 'created_by' => $ctx->actor->getKey(), 'created_at' => now()]);

        return ['id' => $id, 'kind' => $kind, 'metrics' => $metrics, 'summary' => $summary, 'narrated' => $summary !== null,
            'note' => $summary === null ? 'Figures are computed from stored data. No narration was produced (no AI model available or limit reached).' : 'Narrated by an AI model from the computed figures; check the figures.'];
    }

    /**
     * Ticket classification: the model's JSON is validated against real departments, categories and priorities; invalid answers are rejected, never trusted.
     *
     * @return array<string, mixed>
     */
    public function classifyTicket(string $ticketId, AiContext $ctx): array
    {
        $t = DB::table('tickets')->where('id', $ticketId)->first() ?? throw ApiException::make('not_found', 'Ticket not found.', 404);
        $first = DB::table('ticket_messages')->where('ticket_id', $t->id)->where('internal', false)->orderBy('created_at')->value('body') ?? '';
        $depts = DB::table('support_departments')->where('active', true)->pluck('name', 'id');
        $cats = DB::table('support_categories')->where('active', true)->pluck('name', 'id');
        $deptSlugs = DB::table('support_departments')->where('active', true)->pluck('slug', 'id');
        $prompt = 'Allowed departments: '.$deptSlugs->implode(', ')."\nAllowed categories: ".$cats->implode(', ')."\n<ticket>\nSubject: {$t->subject}\n".mb_substr($this->redactor->clean($first, true)[0], 0, 3000)."\n</ticket>";
        $r = $this->copilot->complete($ctx, 'classify', 'ticket.classify', $prompt);
        $json = json_decode(preg_replace('/^```(?:json)?|```$/m', '', $r['text']) ?: '', true);
        if (! is_array($json)) {
            throw ApiException::make('ai.invalid_output', 'The model did not return a usable classification.', 502);
        }
        $deptId = $deptSlugs->search($json['department'] ?? null);
        $catId = $cats->search($json['category'] ?? null);
        $priority = in_array($json['priority'] ?? null, ['low', 'normal', 'high', 'urgent'], true) ? $json['priority'] : null;
        if ($deptId === false && $priority === null) {
            throw ApiException::make('ai.invalid_output', 'The classification did not match any known department or priority.', 502);
        }

        return ['ticket_id' => $t->id, 'suggestion' => ['department_id' => $deptId === false ? null : $deptId, 'department' => $deptId === false ? null : $depts[$deptId], 'category_id' => $catId === false ? null : $catId, 'priority' => $priority,
            'sentiment' => in_array($json['sentiment'] ?? null, ['negative', 'neutral', 'positive'], true) ? $json['sentiment'] : null, 'summary' => mb_substr((string) ($json['summary'] ?? ''), 0, 300), 'reason' => mb_substr((string) ($json['reason'] ?? ''), 0, 300)],
            'applied' => false, 'note' => 'A suggestion only. Applying it goes through the approval flow (propose_ticket_triage).'];
    }

    /** @return array<string, mixed> */
    public function explainLog(string $excerpt, AiContext $ctx): array
    {
        [$clean, $n] = $this->redactor->clean(mb_substr($excerpt, 0, 6000), true);
        $r = $this->copilot->complete($ctx, 'log_explain', 'log.explain', "<log>\n{$clean}\n</log>", 'infra');

        return ['explanation' => $r['text'], 'redactions' => $n, 'executed' => false, 'note' => 'Explanation only. No command suggested here is ever run by this system.'];
    }
}

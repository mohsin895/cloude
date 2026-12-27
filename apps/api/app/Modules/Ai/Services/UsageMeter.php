<?php

declare(strict_types=1);

namespace App\Modules\Ai\Services;

use App\Core\Exceptions\ApiException;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Meters every model call in decimal money and refuses calls once a configured limit is used up. */
final class UsageMeter
{
    /** Price of a call from the model's per-million-token prices, rounded up to a millionth of a unit so spend is never understated. */
    public function cost(int $tokensIn, int $tokensOut, string $inPerMillion, string $outPerMillion): string
    {
        $c = BigDecimal::of($inPerMillion)->multipliedBy($tokensIn)->plus(BigDecimal::of($outPerMillion)->multipliedBy($tokensOut))->dividedBy('1000000', 6, RoundingMode::UP);

        return (string) $c;
    }

    /** @throws ApiException when any applicable limit is reached */
    public function guard(AiContext $ctx): void
    {
        $now = now()->utc();
        $limits = DB::table('ai_limits')->where(function ($q) use ($ctx) {
            $q->where('scope', 'global')
                ->orWhere(fn ($w) => $w->where('scope', 'audience')->where('scope_key', $ctx->audience))
                ->orWhere(fn ($w) => $w->where('scope', 'actor')->whereIn('scope_key', [$ctx->actor->getKey(), '*']));
            if ($ctx->organizationId) {
                $q->orWhere(fn ($w) => $w->where('scope', 'organization')->whereIn('scope_key', [$ctx->organizationId, '*']));
            }
        })->get();
        foreach ($limits as $l) {
            $since = $l->period === 'day' ? $now->startOfDay() : $now->startOfMonth();
            $q = DB::table('ai_usage')->where('occurred_at', '>=', $since)->where('status', '!=', 'blocked');
            match ($l->scope) {
                'audience' => $q->where('audience', $l->scope_key),
                // scope_key '*' is a default that applies to each organisation / actor on its own.
                'organization' => $q->where('organization_id', $ctx->organizationId),
                'actor' => $q->where('actor_id', $ctx->actor->getKey()),
                default => null,
            };
            $row = $q->selectRaw('count(*) as n, coalesce(sum(tokens_in + tokens_out), 0) as t, coalesce(sum(cost), 0) as c')->first();
            $hit = ($l->max_requests !== null && (int) $row->n >= (int) $l->max_requests) ? 'requests'
                : (($l->max_tokens !== null && (int) $row->t >= (int) $l->max_tokens) ? 'tokens'
                : (($l->max_cost !== null && BigDecimal::of((string) $row->c)->isGreaterThanOrEqualTo($l->max_cost)) ? 'cost' : null));
            if ($hit) {
                $this->record($ctx, 'limit', null, null, 0, 0, '0', 'USD', 'blocked', 'ai.limit_reached', null, null, null, null);
                throw ApiException::make('ai.limit_reached', $ctx->isStaff()
                    ? "The AI usage limit for {$l->scope}".($l->scope_key ? " {$l->scope_key}" : '')." ({$l->period}, {$hit}) is used up."
                    : 'The assistant has reached its usage limit for now. Please try again later, or contact support.', 429);
            }
        }
    }

    public function record(AiContext $ctx, string $feature, ?object $model, ?string $conversationId, int $in, int $out, string $cost, string $currency, string $status, ?string $errorCode, ?int $latencyMs, ?string $promptKey, ?int $promptVersion, ?string $unused): void
    {
        DB::table('ai_usage')->insert([
            'id' => strtolower((string) Str::ulid()), 'occurred_at' => now(), 'audience' => $ctx->audience, 'feature' => $feature, 'organization_id' => $ctx->organizationId,
            'actor_type' => $ctx->actorType(), 'actor_id' => $ctx->actor->getKey(), 'conversation_id' => $conversationId, 'model_id' => $model->id ?? null, 'model_name' => $model->model ?? null,
            'tokens_in' => $in, 'tokens_out' => $out, 'cost' => $cost, 'currency' => $currency, 'status' => $status, 'error_code' => $errorCode, 'latency_ms' => $latencyMs,
            'prompt_key' => $promptKey, 'prompt_version' => $promptVersion,
        ]);
    }
}

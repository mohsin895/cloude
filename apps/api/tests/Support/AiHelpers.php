<?php

declare(strict_types=1);

use App\Modules\Ai\Models\AiProvider;
use App\Modules\Ai\Providers\ScriptedProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** A scripted (test-only) provider, one model and assignments for the given audiences. Prices are test values. */
function aiEnable(array $audiences = ['customer', 'admin', 'infra'], bool $verified = true): string
{
    ScriptedProvider::reset();
    Cache::forget('ai.scripted.seen');
    $p = AiProvider::query()->create(['slug' => 'scripted-'.Str::lower(Str::random(5)), 'label' => 'Scripted (test)', 'kind' => 'scripted', 'enabled' => $verified, 'test_ok' => $verified ? true : null, 'tested_at' => $verified ? now() : null]);
    $m = strtolower((string) Str::ulid());
    DB::table('ai_models')->insert(['id' => $m, 'provider_id' => $p->id, 'model' => 'scripted-1', 'label' => 'Scripted 1', 'currency' => 'USD', 'input_per_million' => '3.000000', 'output_per_million' => '15.000000',
        'max_output_tokens' => 1024, 'context_tokens' => 100000, 'temperature' => 0.2, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    foreach ($audiences as $a) {
        DB::table('ai_assignments')->updateOrInsert(['audience' => $a], ['model_id' => $m, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    return $m;
}

function aiSay(string $text, int $in = 100, int $out = 50): void
{
    ScriptedProvider::queue(['text' => $text, 'tokens_in' => $in, 'tokens_out' => $out]);
}

/** @param array<string, mixed> $args */
function aiCall(string $tool, array $args = [], string $text = ''): void
{
    ScriptedProvider::queue(['text' => $text, 'tool_calls' => [['id' => 'call_'.Str::random(6), 'name' => $tool, 'arguments' => $args]], 'tokens_in' => 120, 'tokens_out' => 30]);
}

function aiUrl(array $c, string $path): string
{
    return '/api/v1/organizations/'.$c['org']->id.'/ai/'.$path;
}

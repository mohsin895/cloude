<?php

declare(strict_types=1);

use App\Modules\Ai\Models\AiProvider;
use App\Modules\Ai\Providers\AiProviderException;
use App\Modules\Ai\Providers\AnthropicProvider;
use App\Modules\Ai\Providers\OpenAiCompatibleProvider;
use App\Modules\Ai\Providers\ProviderFactory;
use App\Modules\Ai\Services\Redactor;
use App\Modules\Ai\Services\UsageMeter;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

$req = ['system' => 'Be brief.', 'messages' => [['role' => 'user', 'content' => 'hi']], 'tools' => [['name' => 'kb_search', 'description' => 'Search', 'schema' => ['type' => 'object', 'properties' => ['query' => ['type' => 'string']]]]], 'model' => 'm-1', 'max_tokens' => 200, 'temperature' => 0.2];

it('maps the neutral request to the Anthropic Messages API and parses text and tool use', function () use ($req) {
    Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => 'Let me look.'], ['type' => 'tool_use', 'id' => 'tu_1', 'name' => 'kb_search', 'input' => ['query' => 'ssl']]], 'stop_reason' => 'tool_use', 'usage' => ['input_tokens' => 11, 'output_tokens' => 7]])]);
    $res = (new AnthropicProvider('sk-ant-test-key', 'https://api.anthropic.com'))->chat($req);
    expect($res['text'])->toBe('Let me look.')->and($res['tool_calls'][0])->toBe(['id' => 'tu_1', 'name' => 'kb_search', 'arguments' => ['query' => 'ssl']])->and($res['stop'])->toBe('tool_use')->and($res['tokens_in'])->toBe(11)->and($res['tokens_out'])->toBe(7);
    Http::assertSent(function (Request $r) {
        $b = $r->data();

        return str_ends_with($r->url(), '/v1/messages') && $r->hasHeader('x-api-key', 'sk-ant-test-key') && $r->hasHeader('anthropic-version') && $b['model'] === 'm-1' && $b['system'] === 'Be brief.' && $b['tools'][0]['input_schema']['type'] === 'object' && $b['max_tokens'] === 200;
    });
});

it('sends tool results back to Anthropic as a user tool_result block', function () use ($req) {
    Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => 'Done']], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1]])]);
    $req['messages'] = [['role' => 'user', 'content' => 'q'], ['role' => 'assistant', 'content' => '', 'tool_calls' => [['id' => 'tu_1', 'name' => 'kb_search', 'arguments' => ['query' => 'x']]]], ['role' => 'tool', 'tool_call_id' => 'tu_1', 'content' => 'result']];
    (new AnthropicProvider('sk-ant-test-key', 'https://api.anthropic.com'))->chat($req);
    Http::assertSent(function (Request $r) {
        $m = $r->data()['messages'];

        return $m[1]['content'][0]['type'] === 'tool_use' && $m[2]['role'] === 'user' && $m[2]['content'][0]['type'] === 'tool_result' && $m[2]['content'][0]['tool_use_id'] === 'tu_1';
    });
});

it('maps Anthropic and OpenAI errors to stable codes without leaking the key', function (int $status, string $code) use ($req) {
    Http::fake(['*' => Http::response(['error' => ['message' => 'nope sk-ant-test-key']], $status)]);
    try {
        (new AnthropicProvider('sk-ant-test-key', 'https://api.anthropic.com'))->chat($req);
        $this->fail('expected an exception');
    } catch (AiProviderException $e) {
        expect($e->errorCode)->toBe($code)->and($e->getMessage())->not->toContain('sk-ant-test-key');
    }
})->with([[401, 'ai.provider_auth'], [429, 'ai.provider_rate_limited'], [500, 'ai.provider_error']]);

it('speaks OpenAI-compatible chat completions including tools and usage', function () use ($req) {
    Http::fake(['llm.example.test/*' => Http::response(['choices' => [['message' => ['content' => null, 'tool_calls' => [['id' => 'c1', 'type' => 'function', 'function' => ['name' => 'kb_search', 'arguments' => '{"query":"dns"}']]]], 'finish_reason' => 'tool_calls']], 'usage' => ['prompt_tokens' => 20, 'completion_tokens' => 5]])]);
    $res = (new OpenAiCompatibleProvider('key-123456', 'https://llm.example.test/v1'))->chat($req);
    expect($res['tool_calls'][0]['arguments'])->toBe(['query' => 'dns'])->and($res['stop'])->toBe('tool_use')->and($res['tokens_in'])->toBe(20)->and($res['tokens_out'])->toBe(5);
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/chat/completions') && $r->hasHeader('Authorization', 'Bearer key-123456') && $r->data()['messages'][0]['role'] === 'system' && $r->data()['tools'][0]['function']['name'] === 'kb_search');
});

it('treats malformed tool arguments as an empty object rather than failing or executing anything', function () use ($req) {
    Http::fake(['llm.example.test/*' => Http::response(['choices' => [['message' => ['content' => 'x', 'tool_calls' => [['id' => 'c1', 'type' => 'function', 'function' => ['name' => 'kb_search', 'arguments' => '{not json']]]], 'finish_reason' => 'tool_calls']], 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1]])]);
    expect((new OpenAiCompatibleProvider('key-123456', 'https://llm.example.test/v1'))->chat($req)['tool_calls'][0]['arguments'])->toBe([]);
});

it('refuses the scripted provider in production and unconfigured providers', function () {
    $p = new AiProvider(['kind' => 'scripted']);
    app()->detectEnvironment(fn () => 'production');
    expect(fn () => app(ProviderFactory::class)->make($p))->toThrow(AiProviderException::class);
    app()->detectEnvironment(fn () => 'testing');
    expect(fn () => app(ProviderFactory::class)->make(new AiProvider(['kind' => 'anthropic'])))->toThrow(AiProviderException::class);
});

it('stores provider credentials encrypted and never returns them from the API', function () {
    [, $tok] = supStaff('super-admin');
    $r = test()->postJson('/api/v1/staff/ai/providers', ['slug' => 'anthropic-main', 'label' => 'Anthropic', 'kind' => 'anthropic', 'api_key' => 'sk-ant-secret-value-123'], H($tok))->assertOk();
    $raw = DB::table('ai_providers')->where('id', $r->json('data.id'))->value('credentials');
    expect($raw)->not->toContain('sk-ant-secret');
    $cfg = test()->getJson('/api/v1/staff/ai/config', H($tok))->assertOk();
    expect($cfg->getContent())->not->toContain('sk-ant-secret')->and($cfg->json('data.providers.0.has_credentials'))->toBeTrue();
});

it('cannot enable a provider before a successful real test call', function () {
    [, $tok] = supStaff('super-admin');
    $id = test()->postJson('/api/v1/staff/ai/providers', ['slug' => 'oa', 'label' => 'OA', 'kind' => 'openai_compatible', 'api_key' => 'key-abcdefgh', 'base_url' => 'https://llm.example.test/v1'], H($tok))->json('data.id');
    test()->postJson("/api/v1/staff/ai/providers/{$id}/enable", ['enabled' => true], H($tok))->assertStatus(422)->assertJsonPath('code', 'ai.provider_untested');
    test()->postJson("/api/v1/staff/ai/providers/{$id}/test", [], H($tok))->assertStatus(422)->assertJsonPath('code', 'ai.no_model');
    test()->postJson('/api/v1/staff/ai/models', ['provider_id' => $id, 'model' => 'm-1', 'label' => 'M1', 'currency' => 'USD', 'input_per_million' => '1.5', 'output_per_million' => '6', 'max_output_tokens' => 512, 'temperature' => 0.2], H($tok))->assertOk();
    Http::fake(['llm.example.test/*' => Http::response(['error' => ['message' => 'bad key']], 401)]);
    test()->postJson("/api/v1/staff/ai/providers/{$id}/test", [], H($tok))->assertOk()->assertJsonPath('data.ok', false);
    test()->postJson("/api/v1/staff/ai/providers/{$id}/enable", ['enabled' => true], H($tok))->assertStatus(422);
    Http::swap(new Factory); // a later stub never overrides an earlier one
    Http::fake(['llm.example.test/*' => Http::response(['choices' => [['message' => ['content' => 'OK'], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 1]])]);
    test()->postJson("/api/v1/staff/ai/providers/{$id}/test", [], H($tok))->assertOk()->assertJsonPath('data.ok', true);
    test()->postJson("/api/v1/staff/ai/providers/{$id}/enable", ['enabled' => true], H($tok))->assertOk();
    // changing the key invalidates the proof
    test()->putJson("/api/v1/staff/ai/providers/{$id}", ['slug' => 'oa', 'label' => 'OA', 'kind' => 'openai_compatible', 'api_key' => 'another-key-123', 'base_url' => 'https://llm.example.test/v1'], H($tok))->assertOk();
    expect(AiProvider::query()->find($id))->enabled->toBeFalse()->test_ok->toBeNull();
});

it('computes cost in decimals, rounding up to six places', function () {
    $m = app(UsageMeter::class);
    expect($m->cost(1000, 500, '3.000000', '15.000000'))->toBe('0.010500')->and($m->cost(1, 1, '3.000000', '15.000000'))->toBe('0.000018')->and($m->cost(0, 0, '3', '15'))->toBe('0.000000');
});

it('redacts keys, tokens, private keys, card numbers and passwords but keeps ordinary text', function () {
    $r = app(Redactor::class);
    [$t, $n] = $r->clean("key sk-abcdefghijklmnopqrstuvwxyz12 token ghp_abcdefghijklmnopqrstuvwxyz0123456789 aws AKIAABCDEFGHIJKLMNOP password=hunter2hunter2 card 4111 1111 1111 1111\n-----BEGIN PRIVATE KEY-----\nabc\n-----END PRIVATE KEY----- order 1234 5678 is fine");
    expect($n)->toBeGreaterThanOrEqual(6)->and($t)->not->toContain('sk-abcdef')->not->toContain('ghp_')->not->toContain('AKIAABC')->not->toContain('hunter2')->not->toContain('4111')->not->toContain('BEGIN PRIVATE')->toContain('order 1234 5678 is fine');
    [$p] = $r->clean('mail a@b.com or +880 1711 223344', true);
    expect($p)->not->toContain('a@b.com');
});

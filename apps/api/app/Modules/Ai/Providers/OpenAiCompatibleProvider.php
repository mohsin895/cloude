<?php

declare(strict_types=1);

namespace App\Modules\Ai\Providers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/** Chat Completions (POST {base}/chat/completions): OpenAI and compatible servers (Azure-style gateways, vLLM, Ollama). Credentials: api_key. */
final class OpenAiCompatibleProvider implements AiProviderContract
{
    public function __construct(private readonly string $apiKey, private readonly string $baseUrl = 'https://api.openai.com/v1') {}

    public function chat(array $request): array
    {
        $messages = [['role' => 'system', 'content' => $request['system']]];
        foreach ($request['messages'] as $m) {
            if ($m['role'] === 'tool') {
                $messages[] = ['role' => 'tool', 'tool_call_id' => $m['tool_call_id'], 'content' => $m['content']];
            } elseif ($m['role'] === 'assistant' && ! empty($m['tool_calls'])) {
                $messages[] = ['role' => 'assistant', 'content' => $m['content'] !== '' ? $m['content'] : null, 'tool_calls' => array_map(fn ($c) => [
                    'id' => $c['id'], 'type' => 'function', 'function' => ['name' => $c['name'], 'arguments' => json_encode((object) $c['arguments'], JSON_THROW_ON_ERROR)],
                ], $m['tool_calls'])];
            } else {
                $messages[] = ['role' => $m['role'], 'content' => $m['content']];
            }
        }
        $body = ['model' => $request['model'], 'messages' => $messages, 'max_completion_tokens' => $request['max_tokens'], 'temperature' => $request['temperature']];
        if ($request['tools']) {
            $body['tools'] = array_map(fn ($t) => ['type' => 'function', 'function' => ['name' => $t['name'], 'description' => $t['description'], 'parameters' => $t['schema']]], $request['tools']);
        }
        try {
            $res = Http::withToken($this->apiKey)->acceptJson()->timeout(60)->post(rtrim($this->baseUrl, '/').'/chat/completions', $body);
        } catch (ConnectionException) {
            throw new AiProviderException('ai.provider_unreachable', 'The AI provider could not be reached.', true);
        }
        if ($res->failed()) {
            throw new AiProviderException($res->status() === 401 || $res->status() === 403 ? 'ai.provider_auth' : ($res->status() === 429 ? 'ai.provider_rate_limited' : 'ai.provider_error'), 'The AI provider rejected the request (HTTP '.$res->status().').', $res->status() === 429 || $res->serverError());
        }
        $d = $res->json();
        $msg = $d['choices'][0]['message'] ?? [];
        $calls = [];
        foreach ((array) ($msg['tool_calls'] ?? []) as $c) {
            $args = json_decode((string) ($c['function']['arguments'] ?? '{}'), true);
            $calls[] = ['id' => (string) $c['id'], 'name' => (string) ($c['function']['name'] ?? ''), 'arguments' => is_array($args) ? $args : []];
        }
        $stop = match ($d['choices'][0]['finish_reason'] ?? '') {
            'stop' => 'end', 'tool_calls' => 'tool_use', 'length' => 'length', default => 'other',
        };

        return ['text' => (string) ($msg['content'] ?? ''), 'tool_calls' => $calls, 'stop' => $stop, 'tokens_in' => (int) ($d['usage']['prompt_tokens'] ?? 0), 'tokens_out' => (int) ($d['usage']['completion_tokens'] ?? 0)];
    }
}

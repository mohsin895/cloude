<?php

declare(strict_types=1);

namespace App\Modules\Ai\Providers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/** Anthropic Messages API (POST /v1/messages). Credentials: api_key. */
final class AnthropicProvider implements AiProviderContract
{
    public const VERSION = '2023-06-01';

    public function __construct(private readonly string $apiKey, private readonly string $baseUrl = 'https://api.anthropic.com') {}

    public function chat(array $request): array
    {
        $messages = [];
        foreach ($request['messages'] as $m) {
            if ($m['role'] === 'tool') {
                $block = ['type' => 'tool_result', 'tool_use_id' => $m['tool_call_id'], 'content' => $m['content']];
                $last = count($messages) - 1;
                if ($last >= 0 && $messages[$last]['role'] === 'user' && is_array($messages[$last]['content']) && ($messages[$last]['content'][0]['type'] ?? '') === 'tool_result') {
                    $messages[$last]['content'][] = $block;   // results of one assistant turn go together in one user message
                } else {
                    $messages[] = ['role' => 'user', 'content' => [$block]];
                }
            } elseif ($m['role'] === 'assistant' && ! empty($m['tool_calls'])) {
                $content = $m['content'] !== '' ? [['type' => 'text', 'text' => $m['content']]] : [];
                foreach ($m['tool_calls'] as $c) {
                    $content[] = ['type' => 'tool_use', 'id' => $c['id'], 'name' => $c['name'], 'input' => (object) $c['arguments']];
                }
                $messages[] = ['role' => 'assistant', 'content' => $content];
            } else {
                $messages[] = ['role' => $m['role'], 'content' => $m['content']];
            }
        }
        $body = ['model' => $request['model'], 'max_tokens' => $request['max_tokens'], 'temperature' => $request['temperature'], 'system' => $request['system'], 'messages' => $messages];
        if ($request['tools']) {
            $body['tools'] = array_map(fn ($t) => ['name' => $t['name'], 'description' => $t['description'], 'input_schema' => $t['schema']], $request['tools']);
        }
        try {
            $res = Http::withHeaders(['x-api-key' => $this->apiKey, 'anthropic-version' => self::VERSION])->acceptJson()->timeout(60)->post(rtrim($this->baseUrl, '/').'/v1/messages', $body);
        } catch (ConnectionException) {
            throw new AiProviderException('ai.provider_unreachable', 'The AI provider could not be reached.', true);
        }
        if ($res->failed()) {
            $retry = $res->status() === 429 || $res->serverError();
            throw new AiProviderException($res->status() === 401 || $res->status() === 403 ? 'ai.provider_auth' : ($res->status() === 429 ? 'ai.provider_rate_limited' : 'ai.provider_error'), 'The AI provider rejected the request (HTTP '.$res->status().').', $retry);
        }
        $d = $res->json();
        $text = '';
        $calls = [];
        foreach ((array) ($d['content'] ?? []) as $b) {
            if (($b['type'] ?? '') === 'text') {
                $text .= (string) ($b['text'] ?? '');
            } elseif (($b['type'] ?? '') === 'tool_use') {
                $calls[] = ['id' => (string) $b['id'], 'name' => (string) $b['name'], 'arguments' => (array) ($b['input'] ?? [])];
            }
        }
        $stop = match ($d['stop_reason'] ?? '') {
            'end_turn', 'stop_sequence' => 'end', 'tool_use' => 'tool_use', 'max_tokens' => 'length', default => 'other',
        };

        return ['text' => $text, 'tool_calls' => $calls, 'stop' => $stop, 'tokens_in' => (int) ($d['usage']['input_tokens'] ?? 0), 'tokens_out' => (int) ($d['usage']['output_tokens'] ?? 0)];
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Ai\Providers;

/**
 * The only way the application talks to a language model. Nothing outside an adapter knows a vendor's wire format.
 *
 * A request is vendor-neutral:
 *   system: string, messages: list<array{role: 'user'|'assistant'|'tool', content: string, tool_calls?: list<array{id,name,arguments}>, tool_call_id?: string}>,
 *   tools: list<array{name, description, schema}>, model: string, max_tokens: int, temperature: float.
 * A response: text (string), tool_calls (list<array{id,name,arguments: array}>), stop (end|tool_use|length|other),
 *   tokens_in, tokens_out (int, as reported by the provider).
 */
interface AiProviderContract
{
    /**
     * @param  array<string, mixed>  $request
     * @return array{text: string, tool_calls: list<array{id: string, name: string, arguments: array<string, mixed>}>, stop: string, tokens_in: int, tokens_out: int}
     *
     * @throws AiProviderException
     */
    public function chat(array $request): array;
}

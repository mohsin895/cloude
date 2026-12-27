<?php

declare(strict_types=1);

namespace App\Modules\Ai\Providers;

use Illuminate\Support\Facades\Cache;

/**
 * Plays back responses that a developer queued with ScriptedProvider::queue(). It is a test and local-development double,
 * it exists only outside production (ProviderFactory refuses it there) and it never invents an answer: with nothing
 * queued it fails like an unavailable provider.
 */
final class ScriptedProvider implements AiProviderContract
{
    private const KEY = 'ai.scripted.queue';

    /** @param array{text?: string, tool_calls?: list<array{id?: string, name: string, arguments?: array<string, mixed>}>, tokens_in?: int, tokens_out?: int, fail?: string} $response */
    public static function queue(array $response): void
    {
        $q = Cache::get(self::KEY, []);
        $q[] = $response;
        Cache::forever(self::KEY, $q);
    }

    public static function reset(): void
    {
        Cache::forget(self::KEY);
    }

    /** @return list<array<string, mixed>> requests the double has received (for assertions) */
    public static function seen(): array
    {
        return Cache::get('ai.scripted.seen', []);
    }

    public function chat(array $request): array
    {
        $seen = Cache::get('ai.scripted.seen', []);
        $seen[] = $request;
        Cache::forever('ai.scripted.seen', $seen);
        $q = Cache::get(self::KEY, []);
        $next = array_shift($q);
        Cache::forever(self::KEY, $q);
        if ($next === null) {
            throw new AiProviderException('ai.provider_error', 'No scripted response is queued.');
        }
        if (isset($next['fail'])) {
            throw new AiProviderException($next['fail'], 'Scripted failure.');
        }
        $calls = array_map(fn ($c) => ['id' => $c['id'] ?? 'call_'.bin2hex(random_bytes(4)), 'name' => $c['name'], 'arguments' => $c['arguments'] ?? []], $next['tool_calls'] ?? []);

        return ['text' => $next['text'] ?? '', 'tool_calls' => $calls, 'stop' => $calls ? 'tool_use' : 'end', 'tokens_in' => $next['tokens_in'] ?? 100, 'tokens_out' => $next['tokens_out'] ?? 50];
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Ai\Providers;

use App\Modules\Ai\Models\AiProvider;

final class ProviderFactory
{
    public function make(AiProvider $p): AiProviderContract
    {
        $key = (string) ($p->credentials['api_key'] ?? '');

        return match ($p->kind) {
            'anthropic' => $key !== '' ? new AnthropicProvider($key, $p->base_url ?: 'https://api.anthropic.com') : throw new AiProviderException('ai.provider_unconfigured', 'This provider has no API key.'),
            'openai_compatible' => $key !== '' || $p->base_url ? new OpenAiCompatibleProvider($key, $p->base_url ?: 'https://api.openai.com/v1') : throw new AiProviderException('ai.provider_unconfigured', 'This provider has no API key.'),
            'scripted' => app()->isProduction() ? throw new AiProviderException('ai.provider_forbidden', 'The scripted provider is not available in production.') : new ScriptedProvider,
            default => throw new AiProviderException('ai.provider_unconfigured', 'Unknown provider type.'),
        };
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Services;

use App\Modules\Integrations\Models\IntegrationConnection;
use App\Modules\Integrations\Models\IntegrationLog;

/** The only way integration logs are written. Context and message always pass through the redactor, including the connection's own secret values. */
final class IntegrationLogger
{
    /** @param  array<string, mixed>  $context */
    public function write(?IntegrationConnection $c, string $direction, string $event, string $level = 'info', ?string $message = null, array $context = [], ?int $status = null, ?int $ms = null): IntegrationLog
    {
        $secrets = $c?->credentials ? SecretRedactor::valuesOf($c->credentials) : [];
        if ($c?->webhook_secret) {
            $secrets[] = $c->webhook_secret;
        }

        return IntegrationLog::query()->create([
            'connection_id' => $c?->id, 'provider_id' => $c?->provider_id, 'direction' => $direction, 'event' => $event, 'level' => $level,
            'status_code' => $status, 'duration_ms' => $ms, 'message' => $message === null ? null : mb_substr(SecretRedactor::text($message, $secrets), 0, 500),
            'context' => $context === [] ? null : SecretRedactor::array($context), 'created_at' => now(),
        ]);
    }
}

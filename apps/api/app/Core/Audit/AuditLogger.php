<?php

declare(strict_types=1);

namespace App\Core\Audit;

use Brick\Money\Money;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * Writes audit entries. Secrets and credentials are never written: hidden attributes and anything
 * matching the redaction list are replaced by "[redacted]".
 *
 *   app(AuditLogger::class)->record('refund.approved', $refund, context: ['reason' => $reason]);
 */
final class AuditLogger
{
    private const REDACT = ['password', 'remember_token', 'mfa_secret', 'secret', 'token', 'credentials', 'config', 'payout_details', 'secret_value', 'api_key'];

    /**
     * @param  array<string, mixed>|null  $old
     * @param  array<string, mixed>|null  $new
     * @param  array<string, mixed>  $context
     */
    public function record(string $event, ?Model $subject = null, ?array $old = null, ?array $new = null, array $context = [], ?Authenticatable $actor = null): AuditLog
    {
        $request = app()->runningInConsole() && ! app()->runningUnitTests() ? null : request();
        $actor ??= $this->currentActor();
        $hidden = $subject?->getHidden() ?? [];

        return AuditLog::query()->create([
            'event' => $event,
            'actor_type' => $actor instanceof Model ? $actor->getMorphClass() : null,
            'actor_id' => $actor?->getAuthIdentifier(),
            'auditable_type' => $subject?->getMorphClass(),
            'auditable_id' => $subject?->getKey(),
            'old_values' => $old === null ? null : $this->clean($old, $hidden),
            'new_values' => $new === null ? null : $this->clean($new, $hidden),
            'context' => $context ?: null,
            'ip' => $request?->ip(),
            'user_agent' => $request ? mb_substr((string) $request->userAgent(), 0, 500) : null,
            'request_id' => $request?->attributes->get('request_id'),
        ]);
    }

    private function currentActor(): ?Authenticatable
    {
        foreach (['staff', 'sanctum', 'web'] as $guard) {
            try {
                if ($user = auth($guard)->user()) {
                    return $user;
                }
            } catch (\Throwable) {
                // guard not available in this context (e.g. queue worker)
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  list<string>  $hidden
     * @return array<string, mixed>
     */
    private function clean(array $values, array $hidden): array
    {
        $out = [];
        foreach ($values as $key => $value) {
            $sensitive = in_array($key, $hidden, true) || collect(self::REDACT)->contains(fn ($w) => str_contains((string) $key, $w));
            $out[$key] = match (true) {
                $sensitive => '[redacted]',
                $value instanceof Money => ['amount' => (string) $value->getAmount(), 'currency' => $value->getCurrency()->getCurrencyCode()],
                $value instanceof \DateTimeInterface => $value->format(DATE_ATOM),
                $value instanceof \BackedEnum => $value->value,
                default => $value,
            };
        }

        return $out;
    }
}

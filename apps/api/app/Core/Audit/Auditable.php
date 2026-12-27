<?php

declare(strict_types=1);

namespace App\Core\Audit;

use Illuminate\Support\Str;

/**
 * Records created/updated/deleted events for a model into audit_logs, with before/after values of the
 * changed attributes only. Add domain events (approvals, state transitions) explicitly via AuditLogger.
 */
trait Auditable
{
    public static function bootAuditable(): void
    {
        static::created(function ($model) {
            app(AuditLogger::class)->record($model->auditEventName('created'), $model, null, $model->attributesToAudit($model->getAttributes()));
        });

        static::updated(function ($model) {
            $changes = $model->attributesToAudit($model->getChanges());
            unset($changes['updated_at']);
            if ($changes === []) {
                return;
            }
            $old = array_intersect_key($model->getOriginal(), $changes);
            app(AuditLogger::class)->record($model->auditEventName('updated'), $model, $model->attributesToAudit($old), $changes);
        });

        static::deleted(function ($model) {
            app(AuditLogger::class)->record($model->auditEventName('deleted'), $model, $model->attributesToAudit($model->getOriginal()), null);
        });
    }

    public function auditEventName(string $action): string
    {
        return Str::snake(class_basename($this)).'.'.$action;
    }

    /**
     * Raw attributes only (no casts) so the snapshot reflects exactly what was stored.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public function attributesToAudit(array $attributes): array
    {
        $exclude = property_exists($this, 'auditExclude') ? $this->auditExclude : [];

        return array_diff_key($attributes, array_flip($exclude));
    }
}

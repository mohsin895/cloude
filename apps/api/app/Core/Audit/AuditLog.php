<?php

declare(strict_types=1);

namespace App\Core\Audit;

use App\Core\Database\Concerns\AppendOnly;
use App\Core\Database\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Immutable audit trail. UPDATE/DELETE are blocked by a database trigger; retention pruning is done by
 * a privileged maintenance role that drops whole monthly ranges (see docs/database/migrations.md).
 *
 * @property string $id
 * @property string $event
 * @property string|null $actor_type
 * @property string|null $actor_id
 * @property string|null $auditable_type
 * @property string|null $auditable_id
 * @property array<string, mixed>|null $old_values
 * @property array<string, mixed>|null $new_values
 * @property array<string, mixed>|null $context
 * @property CarbonImmutable $created_at
 */
class AuditLog extends Model
{
    use AppendOnly;

    public const UPDATED_AT = null;

    protected $table = 'audit_logs';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'old_values' => 'array',
            'new_values' => 'array',
            'context' => 'array',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @return MorphTo<\Illuminate\Database\Eloquent\Model, $this> */
    public function auditable(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return MorphTo<\Illuminate\Database\Eloquent\Model, $this> */
    public function actor(): MorphTo
    {
        return $this->morphTo();
    }
}

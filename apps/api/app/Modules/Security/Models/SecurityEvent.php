<?php

declare(strict_types=1);

namespace App\Modules\Security\Models;

use App\Core\Database\Concerns\AppendOnly;
use App\Core\Database\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Table `security_events`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string|null $actor_type
 * @property string|null $actor_id
 * @property string $type
 * @property string $severity
 * @property string|null $ip
 * @property string|null $user_agent
 * @property array<array-key, mixed>|null $context
 */
class SecurityEvent extends Model
{
    use AppendOnly;

    protected $table = 'security_events';

    /** @var list<string> */
    protected $fillable = ['actor_type', 'actor_id', 'type', 'severity', 'ip', 'user_agent', 'context'];

    protected function casts(): array
    {
        return [
            'context' => 'array',
        ];
    }

    /** @return MorphTo<\Illuminate\Database\Eloquent\Model, $this> */
    public function actor(): MorphTo
    {
        return $this->morphTo();
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Support\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Table `sla_policies`.
 *
 * @property string $id
 * @property string $name
 * @property string $priority
 * @property int $first_response_minutes
 * @property int $resolution_minutes
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class SlaPolicy extends Model
{
    protected $table = 'sla_policies';

    /** @var list<string> */
    protected $fillable = ['name', 'priority', 'first_response_minutes', 'resolution_minutes'];

    protected function casts(): array
    {
        return [
            'first_response_minutes' => 'integer',
            'resolution_minutes' => 'integer',
        ];
    }

    /** @return HasMany<Ticket, $this> */
    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class, 'sla_policy_id');
    }
}

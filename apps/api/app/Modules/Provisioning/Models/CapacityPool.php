<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `capacity_pools`.
 *
 * @property string $id
 * @property string $location_id
 * @property string $resource
 * @property string $label
 * @property int $total_units
 * @property int $reserved_units
 * @property string $source
 * @property string|null $notes
 * @property CarbonImmutable|null $verified_at
 * @property string|null $updated_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class CapacityPool extends Model
{
    use Auditable;

    protected $table = 'capacity_pools';

    /** @var list<string> */
    protected $fillable = ['location_id', 'resource', 'label', 'total_units', 'reserved_units', 'source', 'notes', 'verified_at', 'updated_by'];

    protected function casts(): array
    {
        return [
            'total_units' => 'integer',
            'reserved_units' => 'integer',
            'verified_at' => 'immutable_datetime',
        ];
    }
}

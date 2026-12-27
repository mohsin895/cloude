<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `plan_locations`.
 *
 * @property string $id
 * @property string $plan_id
 * @property string $location_id
 * @property string $status
 * @property int $sort
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class PlanLocation extends Model
{
    use Auditable;

    protected $table = 'plan_locations';

    /** @var list<string> */
    protected $fillable = ['plan_id', 'location_id', 'status', 'sort'];

    protected function casts(): array
    {
        return [
            'sort' => 'integer',
        ];
    }
}

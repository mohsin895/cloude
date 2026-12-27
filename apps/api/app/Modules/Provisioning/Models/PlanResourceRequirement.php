<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `plan_resource_requirements`.
 *
 * @property string $id
 * @property string $plan_id
 * @property string $resource
 * @property int $units
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class PlanResourceRequirement extends Model
{
    use Auditable;

    protected $table = 'plan_resource_requirements';

    /** @var list<string> */
    protected $fillable = ['plan_id', 'resource', 'units'];

    protected function casts(): array
    {
        return [
            'units' => 'integer',
        ];
    }
}

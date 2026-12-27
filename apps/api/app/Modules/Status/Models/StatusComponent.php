<?php

declare(strict_types=1);

namespace App\Modules\Status\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `status_components`.
 *
 * @property string $id
 * @property string $slug
 * @property string $name
 * @property string|null $group_name
 * @property string|null $description
 * @property int $sort
 * @property bool $visible
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class StatusComponent extends Model
{
    protected $table = 'status_components';

    /** @var list<string> */
    protected $fillable = ['slug', 'name', 'group_name', 'description', 'sort', 'visible'];

    protected function casts(): array
    {
        return [
            'visible' => 'boolean',
            'sort' => 'integer',
        ];
    }
}

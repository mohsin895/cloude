<?php

declare(strict_types=1);

namespace App\Modules\Support\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `support_categories`.
 *
 * @property string $id
 * @property string|null $department_id
 * @property string $slug
 * @property string $name
 * @property bool $active
 * @property int $sort
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class SupportCategory extends Model
{
    protected $table = 'support_categories';

    /** @var list<string> */
    protected $fillable = ['department_id', 'slug', 'name', 'active', 'sort'];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
        ];
    }
}

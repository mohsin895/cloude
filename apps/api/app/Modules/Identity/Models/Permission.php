<?php

declare(strict_types=1);

namespace App\Modules\Identity\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `permissions`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $name
 * @property string $module
 * @property string|null $description
 */
class Permission extends Model
{
    protected $table = 'permissions';

    /** @var list<string> */
    protected $fillable = ['name', 'module', 'description'];

    protected function casts(): array
    {
        return [

        ];
    }
}

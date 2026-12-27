<?php

declare(strict_types=1);

namespace App\Modules\Identity\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Table `roles`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $guard
 * @property string $slug
 * @property string $name
 * @property string|null $description
 * @property bool $is_system
 */
class Role extends Model
{
    use Auditable;

    protected $table = 'roles';

    /** @var list<string> */
    protected $fillable = ['guard', 'slug', 'name', 'description', 'is_system'];

    protected function casts(): array
    {
        return [
            'is_system' => 'boolean',
        ];
    }

    /** @return BelongsToMany<Permission, $this> */
    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class, 'permission_role');
    }
}

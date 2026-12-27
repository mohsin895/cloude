<?php

declare(strict_types=1);

namespace App\Modules\Gpu\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Table `gpu_models`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $slug
 * @property string $vendor
 * @property string $name
 * @property int $memory_gb
 * @property bool $active
 */
class GpuModel extends Model
{
    protected $table = 'gpu_models';

    /** @var list<string> */
    protected $fillable = ['slug', 'vendor', 'name', 'memory_gb', 'active'];

    protected function casts(): array
    {
        return [
            'memory_gb' => 'integer',
            'active' => 'boolean',
        ];
    }

    /** @return HasMany<GpuAllocation, $this> */
    public function allocations(): HasMany
    {
        return $this->hasMany(GpuAllocation::class, 'gpu_model_id');
    }
}

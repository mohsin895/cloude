<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Table `addons`.
 *
 * @property string $id
 * @property string $slug
 * @property string $name
 * @property string|null $description
 * @property string $billing
 * @property string $status
 * @property string $visibility
 * @property int $max_quantity
 * @property string $tax_class
 * @property int $sort
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class Addon extends Model
{
    use Auditable;

    protected $table = 'addons';

    /** @var list<string> */
    protected $fillable = ['slug', 'name', 'description', 'billing', 'status', 'visibility', 'max_quantity', 'tax_class', 'sort'];

    protected function casts(): array
    {
        return [
            'max_quantity' => 'integer',
            'sort' => 'integer',
        ];
    }

    /** @return BelongsToMany<Product, $this> */
    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'addon_product', 'addon_id', 'product_id');
    }

    /** @return HasMany<AddonPrice, $this> */
    public function prices(): HasMany
    {
        return $this->hasMany(AddonPrice::class, 'addon_id');
    }
}

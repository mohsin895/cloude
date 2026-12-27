<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Table `product_groups`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $slug
 * @property string $name
 * @property string|null $description
 * @property int $sort
 * @property bool $visible
 * @property string|null $summary
 * @property string|null $icon
 */
class ProductGroup extends Model
{
    protected $table = 'product_groups';

    /** @var list<string> */
    protected $fillable = ['slug', 'name', 'description', 'sort', 'visible', 'summary', 'icon'];

    protected function casts(): array
    {
        return [
            'sort' => 'integer',
            'visible' => 'boolean',
        ];
    }

    /** @return HasMany<Product, $this> */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class, 'product_group_id');
    }
}

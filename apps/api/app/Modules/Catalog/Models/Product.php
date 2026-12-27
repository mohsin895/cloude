<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use App\Core\Website\RevalidatesWebsite;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Table `products`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string|null $product_group_id
 * @property string $slug
 * @property string $name
 * @property string $kind
 * @property string $summary
 * @property string|null $description
 * @property string $status
 * @property bool $requires_domain
 * @property string|null $provisioning_type
 * @property int $sort
 * @property string $attribute_set
 * @property string $visibility
 * @property bool $requires_location
 * @property bool $quote_only
 * @property string $tax_class
 * @property string|null $search_keywords
 */
class Product extends Model
{
    use Auditable, RevalidatesWebsite;

    protected $table = 'products';

    /** @var list<string> */
    protected $fillable = ['product_group_id', 'slug', 'name', 'kind', 'summary', 'description', 'status', 'requires_domain', 'provisioning_type', 'sort', 'attribute_set', 'visibility', 'requires_location', 'quote_only', 'tax_class', 'search_keywords'];

    protected function casts(): array
    {
        return [
            'requires_location' => 'boolean',
            'quote_only' => 'boolean',
            'requires_domain' => 'boolean',
            'sort' => 'integer',
        ];
    }

    /** @return BelongsTo<ProductGroup, $this> */
    public function productGroup(): BelongsTo
    {
        return $this->belongsTo(ProductGroup::class, 'product_group_id');
    }

    /** @return HasMany<Plan, $this> */
    public function plans(): HasMany
    {
        return $this->hasMany(Plan::class, 'product_id');
    }

    /** @return HasMany<ConfigurableOption, $this> */
    public function options(): HasMany
    {
        return $this->hasMany(ConfigurableOption::class, 'product_id');
    }

    /** @return BelongsToMany<Addon, $this> */
    public function addons(): BelongsToMany
    {
        return $this->belongsToMany(Addon::class, 'addon_product', 'product_id', 'addon_id');
    }

    /** @return list<string> */
    public function websiteCacheTags(): array
    {
        return ['catalog', 'catalog:'.$this->slug];
    }
}

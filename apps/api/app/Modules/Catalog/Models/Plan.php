<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use App\Core\Website\RevalidatesWebsite;
use App\Modules\Pricing\Models\PlanPrice;
use App\Modules\Provisioning\Models\PlanResourceRequirement;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Table `plans`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $product_id
 * @property string $slug
 * @property string $name
 * @property string|null $tagline
 * @property bool $featured
 * @property string $availability
 * @property array<array-key, mixed> $specs
 * @property array<array-key, mixed> $features
 * @property string $status
 * @property int $sort
 * @property string $visibility
 * @property string|null $description
 */
class Plan extends Model
{
    use Auditable, RevalidatesWebsite;

    protected $table = 'plans';

    /** @var list<string> */
    protected $fillable = ['product_id', 'slug', 'name', 'tagline', 'featured', 'availability', 'specs', 'features', 'status', 'sort', 'visibility', 'description'];

    protected function casts(): array
    {
        return [
            'featured' => 'boolean',
            'specs' => 'array',
            'features' => 'array',
            'sort' => 'integer',
        ];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    /** @return HasMany<PlanPrice, $this> */
    public function prices(): HasMany
    {
        return $this->hasMany(PlanPrice::class, 'plan_id');
    }

    /** @return HasMany<PlanAttributeValue, $this> */
    public function attributeValues(): HasMany
    {
        return $this->hasMany(PlanAttributeValue::class, 'plan_id');
    }

    /** @return HasMany<PlanLocation, $this> */
    public function locations(): HasMany
    {
        return $this->hasMany(PlanLocation::class, 'plan_id');
    }

    /** @return HasMany<PlanResourceRequirement, $this> */
    public function requirements(): HasMany
    {
        return $this->hasMany(PlanResourceRequirement::class, 'plan_id');
    }

    /** @return list<string> */
    public function websiteCacheTags(): array
    {
        return ['catalog', 'catalog:'.$this->product()->value('slug')];
    }
}

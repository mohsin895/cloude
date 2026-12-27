<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Table `configurable_options`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $product_id
 * @property string $key
 * @property string $label
 * @property string $type
 * @property bool $required
 * @property int $sort
 * @property string|null $description
 * @property string|null $unit
 * @property int|null $min_quantity
 * @property int|null $max_quantity
 * @property int $step
 * @property list<string>|null $plan_ids
 * @property bool $active
 */
class ConfigurableOption extends Model
{
    protected $table = 'configurable_options';

    /** @var list<string> */
    protected $fillable = ['product_id', 'key', 'label', 'type', 'required', 'sort', 'description', 'unit', 'min_quantity', 'max_quantity', 'step', 'plan_ids', 'active'];

    protected function casts(): array
    {
        return [
            'min_quantity' => 'integer',
            'max_quantity' => 'integer',
            'step' => 'integer',
            'plan_ids' => 'array',
            'active' => 'boolean',
            'required' => 'boolean',
            'sort' => 'integer',
        ];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    /** @return HasMany<ConfigurableOptionValue, $this> */
    public function values(): HasMany
    {
        return $this->hasMany(ConfigurableOptionValue::class, 'configurable_option_id');
    }
}

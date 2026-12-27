<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `plan_attribute_values`.
 *
 * @property string $id
 * @property string $plan_id
 * @property string $catalog_attribute_id
 * @property string|null $value_number
 * @property string|null $value_text
 * @property bool|null $value_bool
 * @property list<string>|null $value_list
 * @property bool $unlimited
 * @property string|null $display
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class PlanAttributeValue extends Model
{
    use Auditable;

    protected $table = 'plan_attribute_values';

    /** @var list<string> */
    protected $fillable = ['plan_id', 'catalog_attribute_id', 'value_number', 'value_text', 'value_bool', 'value_list', 'unlimited', 'display'];

    protected function casts(): array
    {
        return [
            'value_number' => 'decimal:4',
            'value_bool' => 'boolean',
            'value_list' => 'array',
            'unlimited' => 'boolean',
        ];
    }

    /** @return BelongsTo<CatalogAttribute, $this> */
    public function attribute(): BelongsTo
    {
        return $this->belongsTo(CatalogAttribute::class, 'catalog_attribute_id');
    }
}

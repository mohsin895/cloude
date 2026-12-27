<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Table `catalog_attributes`.
 *
 * @property string $id
 * @property string $attribute_set
 * @property string $key
 * @property string $label
 * @property string $data_type
 * @property string|null $unit
 * @property list<string>|null $options
 * @property string|null $help
 * @property bool $filterable
 * @property bool $comparable
 * @property bool $highlight
 * @property int $sort
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class CatalogAttribute extends Model
{
    use Auditable;

    protected $table = 'catalog_attributes';

    /** @var list<string> */
    protected $fillable = ['attribute_set', 'key', 'label', 'data_type', 'unit', 'options', 'help', 'filterable', 'comparable', 'highlight', 'sort'];

    protected function casts(): array
    {
        return [
            'options' => 'array',
            'filterable' => 'boolean',
            'comparable' => 'boolean',
            'highlight' => 'boolean',
            'sort' => 'integer',
        ];
    }

    /** @return HasMany<PlanAttributeValue, $this> */
    public function values(): HasMany
    {
        return $this->hasMany(PlanAttributeValue::class, 'catalog_attribute_id');
    }
}

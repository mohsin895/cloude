<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `configurable_option_values`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $configurable_option_id
 * @property string $value
 * @property string $label
 * @property int $sort
 * @property bool $is_default
 * @property bool $active
 * @property array<string, mixed>|null $metadata
 */
class ConfigurableOptionValue extends Model
{
    protected $table = 'configurable_option_values';

    /** @var list<string> */
    protected $fillable = ['configurable_option_id', 'value', 'label', 'sort', 'is_default', 'active', 'metadata'];

    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
            'active' => 'boolean',
            'metadata' => 'array',
            'sort' => 'integer',
        ];
    }

    /** @return BelongsTo<ConfigurableOption, $this> */
    public function configurableOption(): BelongsTo
    {
        return $this->belongsTo(ConfigurableOption::class, 'configurable_option_id');
    }
}

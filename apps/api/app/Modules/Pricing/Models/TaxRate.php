<?php

declare(strict_types=1);

namespace App\Modules\Pricing\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `tax_rates`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $country_code
 * @property string|null $region
 * @property string $name
 * @property string $rate_percent
 * @property bool $inclusive
 * @property array<array-key, mixed>|null $applies_to
 * @property CarbonImmutable $effective_from
 * @property CarbonImmutable|null $effective_to
 * @property bool $active
 * @property string|null $tax_class
 * @property int $priority
 */
class TaxRate extends Model
{
    use Auditable;

    protected $table = 'tax_rates';

    /** @var list<string> */
    protected $fillable = ['country_code', 'region', 'name', 'rate_percent', 'inclusive', 'applies_to', 'effective_from', 'effective_to', 'active', 'tax_class', 'priority'];

    protected function casts(): array
    {
        return [
            'priority' => 'integer',
            'rate_percent' => 'decimal:4',
            'inclusive' => 'boolean',
            'applies_to' => 'array',
            'effective_from' => 'immutable_date',
            'effective_to' => 'immutable_date',
            'active' => 'boolean',
        ];
    }
}

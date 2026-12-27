<?php

declare(strict_types=1);

namespace App\Modules\Pricing\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `pricing_regions`.
 *
 * @property string $id
 * @property string $code
 * @property string $name
 * @property list<string> $country_codes
 * @property string $default_currency
 * @property bool $active
 * @property int $sort
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class PricingRegion extends Model
{
    use Auditable;

    protected $table = 'pricing_regions';

    /** @var list<string> */
    protected $fillable = ['code', 'name', 'country_codes', 'default_currency', 'active', 'sort'];

    protected function casts(): array
    {
        return [
            'country_codes' => 'array',
            'active' => 'boolean',
            'sort' => 'integer',
        ];
    }
}

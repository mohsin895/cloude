<?php

declare(strict_types=1);

namespace App\Modules\Customers\Models;

use App\Core\Database\Model;
use App\Modules\Companies\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `addresses`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $organization_id
 * @property string $type
 * @property string $line1
 * @property string|null $line2
 * @property string $city
 * @property string|null $region
 * @property string|null $postal_code
 * @property string $country_code
 * @property bool $is_default
 */
class Address extends Model
{
    protected $table = 'addresses';

    /** @var list<string> */
    protected $fillable = ['organization_id', 'type', 'line1', 'line2', 'city', 'region', 'postal_code', 'country_code', 'is_default'];

    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
        ];
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }
}

<?php

declare(strict_types=1);

namespace App\Core\Reference;

use App\Core\Database\Concerns\PresentsTimestamps;
use Illuminate\Database\Eloquent\Model;

/**
 * ISO 4217 currency. Primary key is the alphabetic code. `minor_unit` is the number of decimal places
 * of the customer-facing amount; `enabled` controls whether the currency may be priced and billed.
 *
 * @property string $code
 * @property string $name
 * @property int $minor_unit
 * @property string|null $symbol
 * @property bool $enabled
 */
class Currency extends Model
{
    use PresentsTimestamps;

    protected $table = 'currencies';

    protected $primaryKey = 'code';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $dateFormat = 'Y-m-d H:i:sP';

    protected $fillable = ['code', 'name', 'minor_unit', 'symbol', 'enabled'];

    protected function casts(): array
    {
        return ['minor_unit' => 'integer', 'enabled' => 'boolean'];
    }
}

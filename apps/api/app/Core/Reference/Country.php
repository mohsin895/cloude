<?php

declare(strict_types=1);

namespace App\Core\Reference;

use App\Core\Database\Concerns\PresentsTimestamps;
use Illuminate\Database\Eloquent\Model;

/**
 * ISO 3166-1 country. Primary key is the alpha-2 code.
 *
 * @property string $code
 * @property string $name
 * @property string|null $default_currency
 * @property bool $sanctioned
 */
class Country extends Model
{
    use PresentsTimestamps;

    protected $table = 'countries';

    protected $primaryKey = 'code';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $dateFormat = 'Y-m-d H:i:sP';

    protected $fillable = ['code', 'name', 'alpha3', 'default_currency', 'sanctioned'];

    protected function casts(): array
    {
        return ['sanctioned' => 'boolean'];
    }
}

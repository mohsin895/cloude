<?php

declare(strict_types=1);

namespace App\Modules\Providers\Models;

use App\Core\Database\Model;
use App\Core\Website\RevalidatesWebsite;
use Carbon\CarbonImmutable;

/**
 * Table `locations`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $code
 * @property string $city
 * @property string $country_code
 * @property string $region
 * @property string $lat
 * @property string $lon
 * @property string $status
 * @property int $sort
 */
class Location extends Model
{
    use RevalidatesWebsite;

    protected $table = 'locations';

    /** @var list<string> */
    protected $fillable = ['code', 'city', 'country_code', 'region', 'lat', 'lon', 'status', 'sort'];

    protected function casts(): array
    {
        return [
            'lat' => 'decimal:6',
            'lon' => 'decimal:6',
            'sort' => 'integer',
        ];
    }

    /** @return list<string> */
    public function websiteCacheTags(): array
    {
        return ['locations', 'catalog'];
    }
}

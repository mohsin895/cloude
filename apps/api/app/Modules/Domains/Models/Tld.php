<?php

declare(strict_types=1);

namespace App\Modules\Domains\Models;

use App\Core\Database\Model;
use App\Core\Website\RevalidatesWebsite;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Table `tlds`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $tld
 * @property string|null $registry
 * @property bool $privacy_available
 * @property bool $manual
 * @property int $min_years
 * @property int $max_years
 * @property bool $active
 * @property int $sort
 */
class Tld extends Model
{
    use RevalidatesWebsite;

    protected $table = 'tlds';

    /** @var list<string> */
    protected $fillable = ['tld', 'registry', 'privacy_available', 'manual', 'min_years', 'max_years', 'active', 'sort'];

    protected function casts(): array
    {
        return [
            'privacy_available' => 'boolean',
            'manual' => 'boolean',
            'min_years' => 'integer',
            'max_years' => 'integer',
            'active' => 'boolean',
            'sort' => 'integer',
        ];
    }

    /** @return HasMany<TldPrice, $this> */
    public function prices(): HasMany
    {
        return $this->hasMany(TldPrice::class, 'tld_id');
    }

    /** @return HasMany<Domain, $this> */
    public function domains(): HasMany
    {
        return $this->hasMany(Domain::class, 'tld_id');
    }

    /** @return list<string> */
    public function websiteCacheTags(): array
    {
        return ['catalog', 'tlds'];
    }
}

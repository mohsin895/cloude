<?php

declare(strict_types=1);

namespace App\Modules\Providers\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Table `providers`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $adapter
 * @property string $name
 * @property string $type
 * @property string $status
 */
class Provider extends Model
{
    use Auditable;

    protected $table = 'providers';

    /** @var list<string> */
    protected $fillable = ['adapter', 'name', 'type', 'status'];

    protected function casts(): array
    {
        return [

        ];
    }

    /** @return HasMany<ProviderAccount, $this> */
    public function accounts(): HasMany
    {
        return $this->hasMany(ProviderAccount::class, 'provider_id');
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Servers\Models;

use App\Core\Database\Model;
use App\Modules\Providers\Models\ProviderAccount;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Table `os_templates`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string|null $provider_account_id
 * @property string $slug
 * @property string $name
 * @property string $family
 * @property string|null $version
 * @property bool $active
 */
class OsTemplate extends Model
{
    protected $table = 'os_templates';

    /** @var list<string> */
    protected $fillable = ['provider_account_id', 'slug', 'name', 'family', 'version', 'active', 'kind', 'provider_ref', 'driver_version', 'cuda_version', 'gpu_vendor', 'min_disk_gb', 'sort'];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
        ];
    }

    /** @return BelongsTo<ProviderAccount, $this> */
    public function providerAccount(): BelongsTo
    {
        return $this->belongsTo(ProviderAccount::class, 'provider_account_id');
    }

    /** @return HasMany<Server, $this> */
    public function servers(): HasMany
    {
        return $this->hasMany(Server::class, 'os_template_id');
    }
}

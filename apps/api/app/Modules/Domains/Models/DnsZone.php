<?php

declare(strict_types=1);

namespace App\Modules\Domains\Models;

use App\Core\Database\Model;
use App\Modules\Companies\Models\Organization;
use App\Modules\Providers\Models\ProviderAccount;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Table `dns_zones`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $organization_id
 * @property string|null $domain_id
 * @property string $name
 * @property string|null $provider_account_id
 * @property string $status
 */
class DnsZone extends Model
{
    protected $table = 'dns_zones';

    /** @var list<string> */
    protected $fillable = ['organization_id', 'domain_id', 'name', 'provider_account_id', 'status'];

    protected function casts(): array
    {
        return [

        ];
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    /** @return BelongsTo<Domain, $this> */
    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class, 'domain_id');
    }

    /** @return BelongsTo<ProviderAccount, $this> */
    public function providerAccount(): BelongsTo
    {
        return $this->belongsTo(ProviderAccount::class, 'provider_account_id');
    }

    /** @return HasMany<DnsRecord, $this> */
    public function records(): HasMany
    {
        return $this->hasMany(DnsRecord::class, 'dns_zone_id');
    }
}

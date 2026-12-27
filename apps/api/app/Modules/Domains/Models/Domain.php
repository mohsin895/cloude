<?php

declare(strict_types=1);

namespace App\Modules\Domains\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use App\Modules\Companies\Models\Organization;
use App\Modules\Provisioning\Models\Service;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Table `domains`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $service_id
 * @property string $organization_id
 * @property string $fqdn
 * @property string $tld_id
 * @property string|null $registrar_ref
 * @property string $status
 * @property CarbonImmutable|null $registered_at
 * @property CarbonImmutable|null $expires_at
 * @property bool $auto_renew
 * @property bool $locked
 * @property bool $privacy
 * @property array<array-key, mixed>|null $nameservers
 */
class Domain extends Model
{
    use Auditable;

    protected $table = 'domains';

    /** @var list<string> */
    protected $fillable = ['service_id', 'organization_id', 'fqdn', 'tld_id', 'registrar_ref', 'status', 'registered_at', 'expires_at', 'auto_renew', 'locked', 'privacy', 'nameservers'];

    protected function casts(): array
    {
        return [
            'registered_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'auto_renew' => 'boolean',
            'locked' => 'boolean',
            'privacy' => 'boolean',
            'nameservers' => 'array',
        ];
    }

    /** @return BelongsTo<Service, $this> */
    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class, 'service_id');
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    /** @return BelongsTo<Tld, $this> */
    public function tld(): BelongsTo
    {
        return $this->belongsTo(Tld::class, 'tld_id');
    }

    /** @return HasMany<DomainContact, $this> */
    public function contacts(): HasMany
    {
        return $this->hasMany(DomainContact::class, 'domain_id');
    }

    /** @return HasMany<DnsZone, $this> */
    public function zones(): HasMany
    {
        return $this->hasMany(DnsZone::class, 'domain_id');
    }
}

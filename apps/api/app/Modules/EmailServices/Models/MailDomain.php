<?php

declare(strict_types=1);

namespace App\Modules\EmailServices\Models;

use App\Core\Database\Model;
use App\Modules\Companies\Models\Organization;
use App\Modules\Provisioning\Models\Service;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Table `mail_domains`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $service_id
 * @property string $organization_id
 * @property string $domain
 * @property string|null $dkim_selector
 * @property string|null $dkim_public_key
 * @property string $spf_status
 * @property string $dkim_status
 * @property string $dmarc_status
 * @property CarbonImmutable|null $verified_at
 */
class MailDomain extends Model
{
    protected $table = 'mail_domains';

    /** @var list<string> */
    protected $fillable = ['service_id', 'organization_id', 'domain', 'dkim_selector', 'dkim_public_key', 'spf_status', 'dkim_status', 'dmarc_status', 'verified_at'];

    protected function casts(): array
    {
        return [
            'verified_at' => 'immutable_datetime',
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

    /** @return HasMany<Mailbox, $this> */
    public function mailboxes(): HasMany
    {
        return $this->hasMany(Mailbox::class, 'mail_domain_id');
    }

    /** @return HasMany<MailAlias, $this> */
    public function aliases(): HasMany
    {
        return $this->hasMany(MailAlias::class, 'mail_domain_id');
    }
}

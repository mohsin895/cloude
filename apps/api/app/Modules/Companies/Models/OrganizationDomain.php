<?php

declare(strict_types=1);

namespace App\Modules\Companies\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Email domain claimed by an organisation (SSO discovery). Verified by a DNS TXT record
 * `nelsis-verification=<token>` on the domain.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $domain
 * @property string $verification_token
 * @property CarbonImmutable|null $verified_at
 */
class OrganizationDomain extends Model
{
    protected $table = 'organization_domains';

    protected $fillable = ['organization_id', 'domain', 'verification_token', 'verified_at'];

    protected function casts(): array
    {
        return ['verified_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}

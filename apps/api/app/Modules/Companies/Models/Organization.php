<?php

declare(strict_types=1);

namespace App\Modules\Companies\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use App\Core\Support\Money\MoneyCast;
use App\Modules\Customers\Models\Address;
use App\Modules\Customers\Models\CustomerNote;
use App\Modules\Customers\Models\KycSubmission;
use App\Modules\Identity\Models\User;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Table `organizations`.
 *
 * @property string $id
 * @property bool $auto_pay_from_wallet
 * @property string|null $billing_email
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $name
 * @property string|null $legal_name
 * @property string $slug
 * @property string|null $tax_id
 * @property string|null $country_code
 * @property string $default_currency
 * @property string|null $timezone
 * @property string $status
 * @property string $kyc_status
 * @property Money $credit_limit
 * @property string $owner_id
 * @property string|null $parent_id
 * @property array<int, string>|null $tags
 */
class Organization extends Model
{
    use Auditable;

    protected $table = 'organizations';

    /** @var list<string> */
    protected $fillable = ['name', 'legal_name', 'slug', 'tax_id', 'country_code', 'default_currency', 'timezone', 'status', 'kyc_status', 'credit_limit', 'owner_id', 'auto_pay_from_wallet', 'billing_email'];

    protected function casts(): array
    {
        return [
            'credit_limit' => MoneyCast::class.':default_currency',
            'auto_pay_from_wallet' => 'boolean',
            'tags' => 'array',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /** @return HasMany<OrganizationMember, $this> */
    public function members(): HasMany
    {
        return $this->hasMany(OrganizationMember::class, 'organization_id');
    }

    /** @return HasMany<OrganizationInvitation, $this> */
    public function invitations(): HasMany
    {
        return $this->hasMany(OrganizationInvitation::class, 'organization_id');
    }

    /** @return HasMany<Address, $this> */
    public function addresses(): HasMany
    {
        return $this->hasMany(Address::class, 'organization_id');
    }

    /** @return HasMany<KycSubmission, $this> */
    public function kycSubmissions(): HasMany
    {
        return $this->hasMany(KycSubmission::class, 'organization_id');
    }

    /** @return HasMany<CustomerNote, $this> */
    public function notes(): HasMany
    {
        return $this->hasMany(CustomerNote::class, 'organization_id');
    }
}

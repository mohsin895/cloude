<?php

declare(strict_types=1);

namespace App\Modules\Affiliates\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use App\Core\Reference\Currency;
use App\Modules\Companies\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Table `affiliates`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $organization_id
 * @property string $code
 * @property string $status
 * @property string $commission_rate_percent
 * @property string $currency
 * @property array<array-key, mixed>|null $payout_details
 */
class Affiliate extends Model
{
    use Auditable;

    protected $table = 'affiliates';

    /** @var list<string> */
    protected $fillable = ['organization_id', 'code', 'status', 'commission_rate_percent', 'currency', 'payout_details'];

    /** @var list<string> */
    protected $hidden = ['payout_details'];

    protected function casts(): array
    {
        return [
            'commission_rate_percent' => 'decimal:4',
            'payout_details' => 'encrypted:array',
        ];
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    /** @return BelongsTo<Currency, $this> */
    public function currencyModel(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency', 'code');
    }

    /** @return HasMany<ReferralClick, $this> */
    public function clicks(): HasMany
    {
        return $this->hasMany(ReferralClick::class, 'affiliate_id');
    }

    /** @return HasMany<Referral, $this> */
    public function referrals(): HasMany
    {
        return $this->hasMany(Referral::class, 'affiliate_id');
    }

    /** @return HasMany<AffiliatePayout, $this> */
    public function payouts(): HasMany
    {
        return $this->hasMany(AffiliatePayout::class, 'affiliate_id');
    }

    /** @return HasMany<Commission, $this> */
    public function commissions(): HasMany
    {
        return $this->hasMany(Commission::class, 'affiliate_id');
    }
}

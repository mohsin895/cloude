<?php

declare(strict_types=1);

namespace App\Modules\Affiliates\Models;

use App\Core\Database\Model;
use App\Modules\Companies\Models\Organization;
use App\Modules\Orders\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Table `referrals`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $affiliate_id
 * @property string $referred_organization_id
 * @property string|null $first_order_id
 */
class Referral extends Model
{
    protected $table = 'referrals';

    /** @var list<string> */
    protected $fillable = ['affiliate_id', 'referred_organization_id', 'first_order_id'];

    protected function casts(): array
    {
        return [

        ];
    }

    /** @return BelongsTo<Affiliate, $this> */
    public function affiliate(): BelongsTo
    {
        return $this->belongsTo(Affiliate::class, 'affiliate_id');
    }

    /** @return BelongsTo<Organization, $this> */
    public function referredOrganization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'referred_organization_id');
    }

    /** @return BelongsTo<Order, $this> */
    public function firstOrder(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'first_order_id');
    }

    /** @return HasMany<Commission, $this> */
    public function commissions(): HasMany
    {
        return $this->hasMany(Commission::class, 'referral_id');
    }
}

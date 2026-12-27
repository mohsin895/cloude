<?php

declare(strict_types=1);

namespace App\Modules\Orders\Models;

use App\Core\Database\Model;
use App\Core\Reference\Currency;
use App\Core\Support\Money\MoneyCast;
use App\Modules\Companies\Models\Organization;
use App\Modules\Pricing\Models\Coupon;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `coupon_redemptions`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $coupon_id
 * @property string $order_id
 * @property string $organization_id
 * @property string $currency
 * @property Money $amount
 */
class CouponRedemption extends Model
{
    protected $table = 'coupon_redemptions';

    /** @var list<string> */
    protected $fillable = ['coupon_id', 'order_id', 'organization_id', 'currency', 'amount'];

    protected function casts(): array
    {
        return [
            'amount' => MoneyCast::class.':currency',
        ];
    }

    /** @return BelongsTo<Coupon, $this> */
    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class, 'coupon_id');
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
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
}

<?php

declare(strict_types=1);

namespace App\Modules\Pricing\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use App\Core\Reference\Currency;
use App\Modules\Orders\Models\CouponRedemption;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Table `coupons`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string|null $code
 * @property string $type
 * @property string $value
 * @property string|null $currency
 * @property array<array-key, mixed>|null $applies_to
 * @property bool $first_cycle_only
 * @property int|null $max_redemptions
 * @property int|null $per_customer_limit
 * @property CarbonImmutable|null $starts_at
 * @property CarbonImmutable|null $ends_at
 * @property bool $active
 * @property string|null $name
 * @property string|null $description
 * @property string $kind
 * @property bool $stackable
 * @property int $priority
 * @property bool $new_customers_only
 * @property int|null $min_term_months
 * @property int|null $recurring_cycles
 * @property list<string>|null $countries
 * @property bool $applies_to_setup
 */
class Coupon extends Model
{
    use Auditable;

    protected $table = 'coupons';

    /** @var list<string> */
    protected $fillable = ['code', 'type', 'value', 'currency', 'applies_to', 'first_cycle_only', 'max_redemptions', 'per_customer_limit', 'starts_at', 'ends_at', 'active', 'name', 'description', 'kind', 'stackable', 'priority', 'new_customers_only', 'min_term_months', 'recurring_cycles', 'countries', 'applies_to_setup'];

    protected function casts(): array
    {
        return [
            'stackable' => 'boolean',
            'priority' => 'integer',
            'new_customers_only' => 'boolean',
            'min_term_months' => 'integer',
            'recurring_cycles' => 'integer',
            'countries' => 'array',
            'applies_to_setup' => 'boolean',
            'value' => 'decimal:4',
            'applies_to' => 'array',
            'first_cycle_only' => 'boolean',
            'max_redemptions' => 'integer',
            'per_customer_limit' => 'integer',
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'active' => 'boolean',
        ];
    }

    /** @return BelongsTo<Currency, $this> */
    public function currencyModel(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency', 'code');
    }

    /** @return HasMany<CouponRedemption, $this> */
    public function redemptions(): HasMany
    {
        return $this->hasMany(CouponRedemption::class, 'coupon_id');
    }
}

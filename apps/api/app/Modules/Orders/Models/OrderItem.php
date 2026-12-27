<?php

declare(strict_types=1);

namespace App\Modules\Orders\Models;

use App\Core\Database\Model;
use App\Core\Reference\Currency;
use App\Core\Support\Money\MoneyCast;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Pricing\Models\PlanPrice;
use App\Modules\Provisioning\Models\Service;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Table `order_items`.
 *
 * @property string $id
 * @property string $kind
 * @property string|null $plan_id
 * @property string|null $cycle
 * @property int|null $years
 * @property string|null $domain
 * @property string|null $location_id
 * @property array<int, array<string, mixed>> $lines
 * @property Money $renewal_amount
 * @property string $status
 * @property string|null $failure_reason
 * @property CarbonImmutable|null $activated_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $order_id
 * @property string $plan_price_id
 * @property string|null $service_id
 * @property string $description
 * @property array<array-key, mixed>|null $config
 * @property int $quantity
 * @property string $currency
 * @property Money $unit_amount
 * @property Money $setup_fee
 * @property Money $discount
 * @property Money $tax
 * @property Money $total
 */
class OrderItem extends Model
{
    protected $table = 'order_items';

    /** @var list<string> */
    protected $fillable = ['order_id', 'plan_price_id', 'service_id', 'description', 'config', 'quantity', 'currency', 'unit_amount', 'setup_fee', 'discount', 'tax', 'total',
        'kind', 'plan_id', 'cycle', 'years', 'domain', 'location_id', 'lines', 'renewal_amount', 'status', 'failure_reason', 'activated_at'];

    protected function casts(): array
    {
        return [
            'config' => 'array',
            'quantity' => 'integer',
            'unit_amount' => MoneyCast::class.':currency',
            'setup_fee' => MoneyCast::class.':currency',
            'discount' => MoneyCast::class.':currency',
            'tax' => MoneyCast::class.':currency',
            'total' => MoneyCast::class.':currency',
            'renewal_amount' => MoneyCast::class.':currency',
            'lines' => 'array',
            'years' => 'integer',
            'activated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    /** @return BelongsTo<PlanPrice, $this> */
    public function planPrice(): BelongsTo
    {
        return $this->belongsTo(PlanPrice::class, 'plan_price_id');
    }

    /** @return BelongsTo<Service, $this> */
    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class, 'service_id');
    }

    /** @return BelongsToMany<Service, $this> */
    public function services(): BelongsToMany
    {
        return $this->belongsToMany(Service::class, 'order_item_services', 'order_item_id', 'service_id')->withPivot('instance')->withTimestamps();
    }

    /** @return BelongsTo<Plan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'plan_id');
    }

    /** @return BelongsTo<Currency, $this> */
    public function currencyModel(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency', 'code');
    }
}

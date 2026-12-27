<?php

declare(strict_types=1);

namespace App\Modules\Orders\Models;

use App\Core\Database\Model;
use App\Modules\Pricing\Models\PlanPrice;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `cart_items`.
 *
 * @property string $id
 * @property string $kind
 * @property string|null $plan_id
 * @property string|null $cycle
 * @property int|null $years
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $cart_id
 * @property string $plan_price_id
 * @property string|null $domain
 * @property array<array-key, mixed>|null $config
 * @property int $quantity
 */
class CartItem extends Model
{
    protected $table = 'cart_items';

    /** @var list<string> */
    protected $fillable = ['cart_id', 'kind', 'plan_id', 'cycle', 'years', 'plan_price_id', 'domain', 'config', 'quantity'];

    protected function casts(): array
    {
        return [
            'config' => 'array',
            'quantity' => 'integer',
            'years' => 'integer',
        ];
    }

    /** @return BelongsTo<Cart, $this> */
    public function cart(): BelongsTo
    {
        return $this->belongsTo(Cart::class, 'cart_id');
    }

    /** @return BelongsTo<PlanPrice, $this> */
    public function planPrice(): BelongsTo
    {
        return $this->belongsTo(PlanPrice::class, 'plan_price_id');
    }
}

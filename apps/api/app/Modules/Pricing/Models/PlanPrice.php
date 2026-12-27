<?php

declare(strict_types=1);

namespace App\Modules\Pricing\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use App\Core\Reference\Currency;
use App\Core\Support\Money\MoneyCast;
use App\Core\Website\RevalidatesWebsite;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Models\Product;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `plan_prices`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $plan_id
 * @property string $cycle
 * @property string $currency
 * @property Money $amount
 * @property Money $setup_fee
 * @property Money|null $regular_amount
 * @property CarbonImmutable $effective_from
 * @property CarbonImmutable|null $effective_to
 * @property string|null $pricing_region_id
 * @property string|null $label
 */
class PlanPrice extends Model
{
    use Auditable, RevalidatesWebsite;

    protected $table = 'plan_prices';

    /** @var list<string> */
    protected $fillable = ['plan_id', 'cycle', 'currency', 'amount', 'setup_fee', 'regular_amount', 'effective_from', 'effective_to', 'pricing_region_id', 'label'];

    protected function casts(): array
    {
        return [
            'amount' => MoneyCast::class.':currency',
            'setup_fee' => MoneyCast::class.':currency',
            'regular_amount' => MoneyCast::class.':currency',
            'effective_from' => 'immutable_datetime',
            'effective_to' => 'immutable_datetime',
        ];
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

    /** @return list<string> */
    public function websiteCacheTags(): array
    {
        return ['catalog', 'catalog:'.Product::query()->whereKey(Plan::query()->whereKey($this->plan_id)->value('product_id'))->value('slug')];
    }
}

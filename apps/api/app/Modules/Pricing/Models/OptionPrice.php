<?php

declare(strict_types=1);

namespace App\Modules\Pricing\Models;

use App\Core\Database\Model;
use App\Core\Reference\Currency;
use App\Core\Support\Money\MoneyCast;
use App\Modules\Catalog\Models\ConfigurableOptionValue;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `option_prices`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $configurable_option_value_id
 * @property string $cycle
 * @property string $currency
 * @property Money $amount
 * @property Money $setup_fee
 */
class OptionPrice extends Model
{
    protected $table = 'option_prices';

    /** @var list<string> */
    protected $fillable = ['configurable_option_value_id', 'cycle', 'currency', 'amount', 'setup_fee'];

    protected function casts(): array
    {
        return [
            'setup_fee' => MoneyCast::class.':currency',
            'amount' => MoneyCast::class.':currency',
        ];
    }

    /** @return BelongsTo<ConfigurableOptionValue, $this> */
    public function configurableOptionValue(): BelongsTo
    {
        return $this->belongsTo(ConfigurableOptionValue::class, 'configurable_option_value_id');
    }

    /** @return BelongsTo<Currency, $this> */
    public function currencyModel(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency', 'code');
    }
}

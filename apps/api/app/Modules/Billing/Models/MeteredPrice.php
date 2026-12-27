<?php

declare(strict_types=1);

namespace App\Modules\Billing\Models;

use App\Core\Database\Model;
use App\Core\Support\Money\MoneyCast;
use Brick\Money\Money;
use Carbon\CarbonImmutable;

/**
 * Table `metered_prices`.
 *
 * @property string $id
 * @property string $plan_id
 * @property string $metric
 * @property string $label
 * @property string $unit
 * @property string $currency
 * @property Money $unit_amount
 * @property string $included_quantity
 * @property CarbonImmutable $effective_from
 * @property CarbonImmutable|null $effective_to
 */
class MeteredPrice extends Model
{
    protected $table = 'metered_prices';

    /** @var list<string> */
    protected $fillable = ['plan_id', 'metric', 'label', 'unit', 'currency', 'unit_amount', 'included_quantity', 'effective_from', 'effective_to'];

    protected function casts(): array
    {
        return ['unit_amount' => MoneyCast::class.':currency', 'included_quantity' => 'decimal:6', 'effective_from' => 'immutable_datetime', 'effective_to' => 'immutable_datetime'];
    }
}

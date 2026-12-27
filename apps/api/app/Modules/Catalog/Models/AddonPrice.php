<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `addon_prices`.
 *
 * @property string $id
 * @property string $addon_id
 * @property string|null $cycle
 * @property string $currency
 * @property string $amount
 * @property string $setup_fee
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class AddonPrice extends Model
{
    use Auditable;

    protected $table = 'addon_prices';

    /** @var list<string> */
    protected $fillable = ['addon_id', 'cycle', 'currency', 'amount', 'setup_fee'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:4',
            'setup_fee' => 'decimal:4',
        ];
    }
}

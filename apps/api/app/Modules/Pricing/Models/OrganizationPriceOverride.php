<?php

declare(strict_types=1);

namespace App\Modules\Pricing\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `organization_price_overrides`.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $plan_id
 * @property string $cycle
 * @property string $currency
 * @property string $amount
 * @property string $setup_fee
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable|null $ends_at
 * @property string|null $note
 * @property string|null $created_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class OrganizationPriceOverride extends Model
{
    use Auditable;

    protected $table = 'organization_price_overrides';

    /** @var list<string> */
    protected $fillable = ['organization_id', 'plan_id', 'cycle', 'currency', 'amount', 'setup_fee', 'starts_at', 'ends_at', 'note', 'created_by'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:4',
            'setup_fee' => 'decimal:4',
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
        ];
    }
}

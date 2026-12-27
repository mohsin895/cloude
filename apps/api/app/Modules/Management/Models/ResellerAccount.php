<?php

declare(strict_types=1);

namespace App\Modules\Management\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `reseller_accounts`.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $tier
 * @property string $status
 * @property string $discount_percent
 * @property string|null $notes
 * @property CarbonImmutable|null $discount_applied_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class ResellerAccount extends Model
{
    use Auditable;

    protected $table = 'reseller_accounts';

    /** @var list<string> */
    protected $fillable = ['organization_id', 'tier', 'status', 'discount_percent', 'notes', 'discount_applied_at'];

    protected function casts(): array
    {
        return ['discount_applied_at' => 'immutable_datetime'];
    }
}

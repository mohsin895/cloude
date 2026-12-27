<?php

declare(strict_types=1);

namespace App\Modules\Management\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `reseller_customers`.
 *
 * @property string $id
 * @property string $reseller_account_id
 * @property string $organization_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class ResellerCustomer extends Model
{
    use Auditable;

    protected $table = 'reseller_customers';

    /** @var list<string> */
    protected $fillable = ['reseller_account_id', 'organization_id'];

    protected function casts(): array
    {
        return [];
    }
}

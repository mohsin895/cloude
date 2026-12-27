<?php

declare(strict_types=1);

namespace App\Modules\Management\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Table `enterprise_accounts`.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $tier
 * @property string $status
 * @property string|null $account_manager_id
 * @property CarbonInterface|null $contract_start
 * @property CarbonInterface|null $contract_end
 * @property string|null $committed_monthly
 * @property string|null $currency
 * @property int|null $payment_terms_days
 * @property string|null $notes
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class EnterpriseAccount extends Model
{
    use Auditable;

    protected $table = 'enterprise_accounts';

    /** @var list<string> */
    protected $fillable = ['organization_id', 'tier', 'status', 'account_manager_id', 'contract_start', 'contract_end', 'committed_monthly', 'currency', 'payment_terms_days', 'notes'];

    protected function casts(): array
    {
        return ['contract_start' => 'date', 'contract_end' => 'date'];
    }
}

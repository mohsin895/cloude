<?php

declare(strict_types=1);

namespace App\Modules\Management\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `approval_policies`.
 *
 * @property string $action
 * @property string $label
 * @property bool $enabled
 * @property string $approver_permission
 * @property string|null $threshold_amount
 * @property string|null $threshold_currency
 * @property int $expires_hours
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class ApprovalPolicy extends Model
{
    use Auditable;

    protected $primaryKey = 'action';

    public $incrementing = false;

    protected $keyType = 'string';

    public function uniqueIds(): array
    {
        return [];
    }

    protected $table = 'approval_policies';

    /** @var list<string> */
    protected $fillable = ['action', 'label', 'enabled', 'approver_permission', 'threshold_amount', 'threshold_currency', 'expires_hours'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean'];
    }
}

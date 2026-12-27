<?php

declare(strict_types=1);

namespace App\Modules\Pricing\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `billing_cycles`.
 *
 * @property string $code
 * @property string $label
 * @property int $months
 * @property bool $active
 * @property int $sort
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class BillingCycle extends Model
{
    use Auditable;

    protected $table = 'billing_cycles';

    protected $primaryKey = 'code';

    protected $keyType = 'string';

    public $incrementing = false;

    /** @var list<string> */
    protected $fillable = ['code', 'label', 'months', 'active', 'sort'];

    protected function casts(): array
    {
        return [
            'months' => 'integer',
            'active' => 'boolean',
            'sort' => 'integer',
        ];
    }
}

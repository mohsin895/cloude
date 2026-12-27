<?php

declare(strict_types=1);

namespace App\Modules\Management\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `quotation_lines`.
 *
 * @property string $id
 * @property string $quotation_id
 * @property string $currency
 * @property int $sort
 * @property string $description
 * @property string|null $plan_id
 * @property string $quantity
 * @property string $unit_amount
 * @property string $discount_percent
 * @property string $line_total
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class QuotationLine extends Model
{
    use Auditable;

    protected $table = 'quotation_lines';

    /** @var list<string> */
    protected $fillable = ['quotation_id', 'sort', 'currency', 'description', 'plan_id', 'quantity', 'unit_amount', 'discount_percent', 'line_total'];

    protected function casts(): array
    {
        return [];
    }
}

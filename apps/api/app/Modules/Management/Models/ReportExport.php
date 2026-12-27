<?php

declare(strict_types=1);

namespace App\Modules\Management\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `report_exports`.
 *
 * @property string $id
 * @property string $report
 * @property string $format
 * @property array<string, mixed> $filters
 * @property int $row_count
 * @property string $staff_user_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class ReportExport extends Model
{
    use Auditable;

    protected $table = 'report_exports';

    /** @var list<string> */
    protected $fillable = ['report', 'format', 'filters', 'row_count', 'staff_user_id'];

    protected function casts(): array
    {
        return ['filters' => 'array'];
    }
}

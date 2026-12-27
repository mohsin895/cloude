<?php

declare(strict_types=1);

namespace App\Modules\Analytics\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `daily_metrics`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property CarbonImmutable $date
 * @property string $metric
 * @property string $dimension_key
 * @property array<array-key, mixed>|null $dimensions
 * @property string $value
 */
class DailyMetric extends Model
{
    protected $table = 'daily_metrics';

    /** @var list<string> */
    protected $fillable = ['date', 'metric', 'dimension_key', 'dimensions', 'value'];

    protected function casts(): array
    {
        return [
            'date' => 'immutable_date',
            'dimensions' => 'array',
            'value' => 'decimal:4',
        ];
    }
}

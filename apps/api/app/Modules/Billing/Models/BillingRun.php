<?php

declare(strict_types=1);

namespace App\Modules\Billing\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `billing_runs`.
 *
 * @property string $id
 * @property string $job
 * @property string $period_key
 * @property string $status
 * @property int $processed
 * @property int $failures
 * @property string|null $error
 * @property CarbonImmutable $started_at
 * @property CarbonImmutable|null $finished_at
 */
class BillingRun extends Model
{
    protected $table = 'billing_runs';

    /** @var list<string> */
    protected $fillable = ['job', 'period_key', 'status', 'processed', 'failures', 'error', 'started_at', 'finished_at'];

    protected function casts(): array
    {
        return ['processed' => 'integer', 'failures' => 'integer', 'started_at' => 'immutable_datetime', 'finished_at' => 'immutable_datetime'];
    }
}

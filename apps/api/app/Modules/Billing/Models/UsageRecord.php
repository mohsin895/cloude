<?php

declare(strict_types=1);

namespace App\Modules\Billing\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `usage_records`.
 *
 * Append-only (a trigger allows setting invoice_id once).
 *
 * @property string $id
 * @property string $subscription_id
 * @property string $organization_id
 * @property string $metric
 * @property string $quantity
 * @property CarbonImmutable $period_start
 * @property CarbonImmutable $period_end
 * @property string $source
 * @property string $idempotency_key
 * @property string|null $invoice_id
 * @property CarbonImmutable $recorded_at
 */
class UsageRecord extends Model
{
    protected $table = 'usage_records';

    /** @var list<string> */
    protected $fillable = ['subscription_id', 'organization_id', 'metric', 'quantity', 'period_start', 'period_end', 'source', 'idempotency_key', 'invoice_id', 'recorded_at'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:6', 'period_start' => 'immutable_datetime', 'period_end' => 'immutable_datetime', 'recorded_at' => 'immutable_datetime'];
    }
}

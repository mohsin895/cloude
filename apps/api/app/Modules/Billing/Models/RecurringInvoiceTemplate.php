<?php

declare(strict_types=1);

namespace App\Modules\Billing\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `recurring_invoice_templates`.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $name
 * @property string $currency
 * @property list<array{description:string, quantity:string, unit_amount:string, tax_class?:string}> $lines
 * @property string $interval
 * @property int $anchor_day
 * @property string $timezone
 * @property int $due_days
 * @property CarbonImmutable $next_run_at
 * @property CarbonImmutable|null $ends_at
 * @property bool $active
 * @property string|null $created_by
 */
class RecurringInvoiceTemplate extends Model
{
    protected $table = 'recurring_invoice_templates';

    /** @var list<string> */
    protected $fillable = ['organization_id', 'name', 'currency', 'lines', 'interval', 'anchor_day', 'timezone', 'due_days', 'next_run_at', 'ends_at', 'active', 'created_by'];

    protected function casts(): array
    {
        return ['lines' => 'array', 'anchor_day' => 'integer', 'due_days' => 'integer', 'next_run_at' => 'immutable_datetime', 'ends_at' => 'immutable_datetime', 'active' => 'boolean'];
    }
}

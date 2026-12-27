<?php

declare(strict_types=1);

namespace App\Modules\Billing\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `invoice_reminders`.
 *
 * @property string $id
 * @property string $invoice_id
 * @property string $kind
 * @property CarbonImmutable $sent_at
 */
class InvoiceReminder extends Model
{
    protected $table = 'invoice_reminders';

    /** @var list<string> */
    protected $fillable = ['invoice_id', 'kind', 'sent_at'];

    protected function casts(): array
    {
        return ['sent_at' => 'immutable_datetime'];
    }
}

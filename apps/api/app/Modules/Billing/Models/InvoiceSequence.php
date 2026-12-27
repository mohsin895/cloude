<?php

declare(strict_types=1);

namespace App\Modules\Billing\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `invoice_sequences`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $billing_entity_id
 * @property int $year
 * @property int $last_number
 */
class InvoiceSequence extends Model
{
    protected $table = 'invoice_sequences';

    /** @var list<string> */
    protected $fillable = ['billing_entity_id', 'year', 'last_number'];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'last_number' => 'integer',
        ];
    }

    /** @return BelongsTo<BillingEntity, $this> */
    public function billingEntity(): BelongsTo
    {
        return $this->belongsTo(BillingEntity::class, 'billing_entity_id');
    }
}

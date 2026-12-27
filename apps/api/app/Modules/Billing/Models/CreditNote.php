<?php

declare(strict_types=1);

namespace App\Modules\Billing\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use App\Core\Reference\Currency;
use App\Core\Support\Money\MoneyCast;
use App\Modules\Identity\Models\StaffUser;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `credit_notes`.
 *
 * @property string $id
 * @property string|null $organization_id
 * @property string $kind
 * @property string $applied_to
 * @property Money $subtotal
 * @property Money $tax_total
 * @property string|null $refund_id
 * @property string|null $idempotency_key
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $invoice_id
 * @property string $number
 * @property string $reason
 * @property string $currency
 * @property Money $total
 * @property CarbonImmutable $issued_at
 * @property string $created_by
 */
class CreditNote extends Model
{
    use Auditable;

    protected $table = 'credit_notes';

    /** @var list<string> */
    protected $fillable = ['invoice_id', 'number', 'reason', 'currency', 'total', 'issued_at', 'created_by', 'organization_id', 'kind', 'applied_to', 'subtotal', 'tax_total', 'refund_id', 'idempotency_key'];

    protected function casts(): array
    {
        return [
            'total' => MoneyCast::class.':currency',
            'subtotal' => MoneyCast::class.':currency',
            'tax_total' => MoneyCast::class.':currency',
            'issued_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'invoice_id');
    }

    /** @return BelongsTo<Currency, $this> */
    public function currencyModel(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency', 'code');
    }

    /** @return BelongsTo<StaffUser, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'created_by');
    }
}

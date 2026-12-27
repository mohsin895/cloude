<?php

declare(strict_types=1);

namespace App\Modules\Payments\Models;

use App\Core\Database\Model;
use App\Core\Reference\Currency;
use App\Core\Support\Money\MoneyCast;
use App\Modules\Billing\Models\Invoice;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `payment_allocations`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $payment_id
 * @property string $invoice_id
 * @property string $currency
 * @property Money $amount
 */
class PaymentAllocation extends Model
{
    protected $table = 'payment_allocations';

    /** @var list<string> */
    protected $fillable = ['payment_id', 'invoice_id', 'currency', 'amount'];

    protected function casts(): array
    {
        return [
            'amount' => MoneyCast::class.':currency',
        ];
    }

    /** @return BelongsTo<Payment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'payment_id');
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
}

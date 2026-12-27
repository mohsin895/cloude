<?php

declare(strict_types=1);

namespace App\Modules\Payments\Models;

use App\Core\Database\Model;
use App\Core\Reference\Currency;
use App\Core\Support\Money\MoneyCast;
use App\Modules\Identity\Models\StaffUser;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `reconciliation_items`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $reconciliation_run_id
 * @property string|null $payment_id
 * @property string $gateway_txn_id
 * @property string $currency
 * @property Money $amount
 * @property string $result
 * @property CarbonImmutable|null $resolved_at
 * @property string|null $resolved_by
 */
class ReconciliationItem extends Model
{
    protected $table = 'reconciliation_items';

    /** @var list<string> */
    protected $fillable = ['reconciliation_run_id', 'payment_id', 'gateway_txn_id', 'currency', 'amount', 'result', 'resolved_at', 'resolved_by'];

    protected function casts(): array
    {
        return [
            'amount' => MoneyCast::class.':currency',
            'resolved_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<ReconciliationRun, $this> */
    public function reconciliationRun(): BelongsTo
    {
        return $this->belongsTo(ReconciliationRun::class, 'reconciliation_run_id');
    }

    /** @return BelongsTo<Payment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'payment_id');
    }

    /** @return BelongsTo<Currency, $this> */
    public function currencyModel(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency', 'code');
    }

    /** @return BelongsTo<StaffUser, $this> */
    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'resolved_by');
    }
}

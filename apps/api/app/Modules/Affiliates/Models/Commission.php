<?php

declare(strict_types=1);

namespace App\Modules\Affiliates\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use App\Core\Reference\Currency;
use App\Core\Support\Money\MoneyCast;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Orders\Models\Order;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `commissions`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $affiliate_id
 * @property string $referral_id
 * @property string $order_id
 * @property string|null $invoice_id
 * @property string $currency
 * @property Money $amount
 * @property string $status
 * @property CarbonImmutable|null $approved_at
 * @property string|null $affiliate_payout_id
 */
class Commission extends Model
{
    use Auditable;

    protected $table = 'commissions';

    /** @var list<string> */
    protected $fillable = ['affiliate_id', 'referral_id', 'order_id', 'invoice_id', 'currency', 'amount', 'status', 'approved_at', 'affiliate_payout_id'];

    protected function casts(): array
    {
        return [
            'amount' => MoneyCast::class.':currency',
            'approved_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Affiliate, $this> */
    public function affiliate(): BelongsTo
    {
        return $this->belongsTo(Affiliate::class, 'affiliate_id');
    }

    /** @return BelongsTo<Referral, $this> */
    public function referral(): BelongsTo
    {
        return $this->belongsTo(Referral::class, 'referral_id');
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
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

    /** @return BelongsTo<AffiliatePayout, $this> */
    public function affiliatePayout(): BelongsTo
    {
        return $this->belongsTo(AffiliatePayout::class, 'affiliate_payout_id');
    }
}

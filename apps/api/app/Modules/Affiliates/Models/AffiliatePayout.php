<?php

declare(strict_types=1);

namespace App\Modules\Affiliates\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use App\Core\Reference\Currency;
use App\Core\Support\Money\MoneyCast;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Table `affiliate_payouts`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $affiliate_id
 * @property string $currency
 * @property Money $amount
 * @property string $status
 * @property string|null $reference
 * @property CarbonImmutable|null $paid_at
 */
class AffiliatePayout extends Model
{
    use Auditable;

    protected $table = 'affiliate_payouts';

    /** @var list<string> */
    protected $fillable = ['affiliate_id', 'currency', 'amount', 'status', 'reference', 'paid_at'];

    protected function casts(): array
    {
        return [
            'amount' => MoneyCast::class.':currency',
            'paid_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Affiliate, $this> */
    public function affiliate(): BelongsTo
    {
        return $this->belongsTo(Affiliate::class, 'affiliate_id');
    }

    /** @return BelongsTo<Currency, $this> */
    public function currencyModel(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency', 'code');
    }

    /** @return HasMany<Commission, $this> */
    public function commissions(): HasMany
    {
        return $this->hasMany(Commission::class, 'affiliate_payout_id');
    }
}

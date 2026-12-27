<?php

declare(strict_types=1);

namespace App\Modules\Wallets\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use App\Core\Reference\Currency;
use App\Core\Support\Money\MoneyCast;
use App\Modules\Billing\Models\LedgerEntry;
use App\Modules\Companies\Models\Organization;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Table `wallets`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $organization_id
 * @property string $currency
 * @property Money $balance
 * @property string $status
 */
class Wallet extends Model
{
    use Auditable;

    protected $table = 'wallets';

    /** @var list<string> */
    protected $fillable = ['organization_id', 'currency', 'balance', 'status'];

    protected function casts(): array
    {
        return [
            'balance' => MoneyCast::class.':currency',
        ];
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    /** @return BelongsTo<Currency, $this> */
    public function currencyModel(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency', 'code');
    }

    /** @return HasMany<LedgerEntry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class, 'wallet_id');
    }
}

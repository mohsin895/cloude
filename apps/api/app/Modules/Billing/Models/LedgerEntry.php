<?php

declare(strict_types=1);

namespace App\Modules\Billing\Models;

use App\Core\Database\Concerns\AppendOnly;
use App\Core\Database\Model;
use App\Core\Reference\Currency;
use App\Core\Support\Money\MoneyCast;
use App\Modules\Companies\Models\Organization;
use App\Modules\Wallets\Models\Wallet;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `ledger_entries`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $ledger_transaction_id
 * @property string $ledger_account_id
 * @property string|null $organization_id
 * @property string|null $wallet_id
 * @property string $currency
 * @property Money $debit
 * @property Money $credit
 */
class LedgerEntry extends Model
{
    use AppendOnly;

    protected $table = 'ledger_entries';

    /** @var list<string> */
    protected $fillable = ['ledger_transaction_id', 'ledger_account_id', 'organization_id', 'wallet_id', 'currency', 'debit', 'credit'];

    protected function casts(): array
    {
        return [
            'debit' => MoneyCast::class.':currency',
            'credit' => MoneyCast::class.':currency',
        ];
    }

    /** @return BelongsTo<LedgerTransaction, $this> */
    public function ledgerTransaction(): BelongsTo
    {
        return $this->belongsTo(LedgerTransaction::class, 'ledger_transaction_id');
    }

    /** @return BelongsTo<LedgerAccount, $this> */
    public function ledgerAccount(): BelongsTo
    {
        return $this->belongsTo(LedgerAccount::class, 'ledger_account_id');
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    /** @return BelongsTo<Wallet, $this> */
    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class, 'wallet_id');
    }

    /** @return BelongsTo<Currency, $this> */
    public function currencyModel(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency', 'code');
    }
}

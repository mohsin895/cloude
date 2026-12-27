<?php

declare(strict_types=1);

namespace App\Modules\Billing\Models;

use App\Core\Database\Concerns\AppendOnly;
use App\Core\Database\Model;
use App\Core\Reference\Currency;
use App\Modules\Companies\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Table `ledger_transactions`.
 *
 * @property string $id
 * @property string|null $reverses_transaction_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $type
 * @property string|null $reference_type
 * @property string|null $reference_id
 * @property string|null $organization_id
 * @property string $currency
 * @property string $description
 * @property CarbonImmutable $occurred_at
 * @property string $idempotency_key
 * @property string|null $created_by_type
 * @property string|null $created_by_id
 */
class LedgerTransaction extends Model
{
    use AppendOnly;

    protected $table = 'ledger_transactions';

    /** @var list<string> */
    protected $fillable = ['type', 'reference_type', 'reference_id', 'organization_id', 'currency', 'description', 'occurred_at', 'idempotency_key', 'created_by_type', 'created_by_id', 'reverses_transaction_id'];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'immutable_datetime',
        ];
    }

    /** @return MorphTo<\Illuminate\Database\Eloquent\Model, $this> */
    public function reference(): MorphTo
    {
        return $this->morphTo();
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

    /** @return MorphTo<\Illuminate\Database\Eloquent\Model, $this> */
    public function createdBy(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return HasMany<LedgerEntry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class, 'ledger_transaction_id');
    }
}

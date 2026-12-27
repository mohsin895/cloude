<?php

declare(strict_types=1);

namespace App\Modules\Payments\Models;

use App\Core\Database\Model;
use App\Modules\Identity\Models\StaffUser;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Table `reconciliation_runs`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $payment_gateway_id
 * @property CarbonImmutable $statement_date
 * @property string $status
 * @property int $matched_count
 * @property int $unmatched_count
 * @property string|null $started_by
 */
class ReconciliationRun extends Model
{
    protected $table = 'reconciliation_runs';

    /** @var list<string> */
    protected $fillable = ['payment_gateway_id', 'statement_date', 'status', 'matched_count', 'unmatched_count', 'started_by'];

    protected function casts(): array
    {
        return [
            'statement_date' => 'immutable_date',
            'matched_count' => 'integer',
            'unmatched_count' => 'integer',
        ];
    }

    /** @return BelongsTo<PaymentGateway, $this> */
    public function paymentGateway(): BelongsTo
    {
        return $this->belongsTo(PaymentGateway::class, 'payment_gateway_id');
    }

    /** @return BelongsTo<StaffUser, $this> */
    public function startedBy(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'started_by');
    }

    /** @return HasMany<ReconciliationItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(ReconciliationItem::class, 'reconciliation_run_id');
    }
}

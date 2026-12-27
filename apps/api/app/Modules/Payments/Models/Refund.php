<?php

declare(strict_types=1);

namespace App\Modules\Payments\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use App\Core\Reference\Currency;
use App\Core\Support\Money\MoneyCast;
use App\Modules\Identity\Models\StaffUser;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Table `refunds`.
 *
 * @property string $id
 * @property string|null $order_id
 * @property string $destination
 * @property string|null $decision_note
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $payment_id
 * @property string $currency
 * @property Money $amount
 * @property string $status
 * @property string $reason
 * @property string|null $gateway_ref
 * @property string|null $requested_by_type
 * @property string|null $requested_by_id
 * @property string|null $approved_by
 * @property CarbonImmutable|null $approved_at
 * @property CarbonImmutable|null $processed_at
 * @property string|null $idempotency_key
 * @property string|null $gateway_status
 * @property array<array-key, mixed>|null $gateway_response
 * @property string|null $failure_reason
 * @property int $attempts
 * @property bool $needs_review
 */
class Refund extends Model
{
    use Auditable;

    protected $table = 'refunds';

    /** @var list<string> */
    protected $fillable = ['payment_id', 'currency', 'amount', 'status', 'reason', 'gateway_ref', 'requested_by_type', 'requested_by_id', 'approved_by', 'approved_at', 'processed_at', 'order_id', 'destination', 'decision_note',
        'idempotency_key', 'gateway_status', 'gateway_response', 'failure_reason', 'attempts', 'needs_review'];

    protected function casts(): array
    {
        return [
            'amount' => MoneyCast::class.':currency',
            'approved_at' => 'immutable_datetime',
            'processed_at' => 'immutable_datetime',
            'gateway_response' => 'array',
            'attempts' => 'integer',
            'needs_review' => 'boolean',
        ];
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

    /** @return MorphTo<\Illuminate\Database\Eloquent\Model, $this> */
    public function requestedBy(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return BelongsTo<StaffUser, $this> */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'approved_by');
    }
}

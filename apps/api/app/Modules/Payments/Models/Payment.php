<?php

declare(strict_types=1);

namespace App\Modules\Payments\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use App\Core\Reference\Currency;
use App\Core\Support\Money\MoneyCast;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Companies\Models\Organization;
use App\Modules\Identity\Models\User;
use App\Modules\Orders\Models\Order;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Table `payments`.
 *
 * @property string $id
 * @property string|null $order_id
 * @property string|null $invoice_id
 * @property string|null $reference
 * @property int $attempt
 * @property string|null $verification_method
 * @property string|null $verified_by
 * @property string|null $customer_reference
 * @property CarbonImmutable|null $customer_submitted_at
 * @property bool $needs_review
 * @property string|null $review_reason
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $organization_id
 * @property string $payment_gateway_id
 * @property string|null $gateway_txn_id
 * @property string $status
 * @property string $currency
 * @property Money $amount
 * @property Money|null $fee
 * @property string|null $method
 * @property string $idempotency_key
 * @property array<array-key, mixed>|null $raw_payload
 * @property CarbonImmutable|null $verified_at
 * @property string|null $failure_reason
 * @property string|null $initiated_by
 * @property bool $livemode
 * @property array<array-key, mixed>|null $provider_data
 * @property string|null $provider_status
 * @property CarbonImmutable|null $provider_checked_at
 * @property int $reconcile_attempts
 */
class Payment extends Model
{
    use Auditable;

    protected $table = 'payments';

    /** @var list<string> */
    protected $fillable = ['organization_id', 'payment_gateway_id', 'gateway_txn_id', 'status', 'currency', 'amount', 'fee', 'method', 'idempotency_key', 'raw_payload', 'verified_at', 'failure_reason', 'initiated_by',
        'order_id', 'invoice_id', 'reference', 'attempt', 'verification_method', 'verified_by', 'customer_reference', 'customer_submitted_at', 'needs_review', 'review_reason', 'expires_at',
        'livemode', 'provider_data', 'provider_status', 'provider_checked_at', 'reconcile_attempts'];

    protected function casts(): array
    {
        return [
            'amount' => MoneyCast::class.':currency',
            'fee' => MoneyCast::class.':currency',
            'raw_payload' => 'array',
            'verified_at' => 'immutable_datetime',
            'attempt' => 'integer',
            'customer_submitted_at' => 'immutable_datetime',
            'needs_review' => 'boolean',
            'expires_at' => 'immutable_datetime',
            'livemode' => 'boolean',
            'provider_data' => 'array',
            'provider_checked_at' => 'immutable_datetime',
            'reconcile_attempts' => 'integer',
        ];
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    /** @return BelongsTo<PaymentGateway, $this> */
    public function paymentGateway(): BelongsTo
    {
        return $this->belongsTo(PaymentGateway::class, 'payment_gateway_id');
    }

    /** @return BelongsTo<Currency, $this> */
    public function currencyModel(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency', 'code');
    }

    /** @return BelongsTo<User, $this> */
    public function initiatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'initiated_by');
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

    /** @return HasMany<PaymentAllocation, $this> */
    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class, 'payment_id');
    }

    /** @return HasMany<Refund, $this> */
    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class, 'payment_id');
    }

    /** @return HasMany<ReconciliationItem, $this> */
    public function reconciliationItems(): HasMany
    {
        return $this->hasMany(ReconciliationItem::class, 'payment_id');
    }
}

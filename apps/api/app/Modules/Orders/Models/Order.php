<?php

declare(strict_types=1);

namespace App\Modules\Orders\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use App\Core\Reference\Currency;
use App\Core\Support\Money\MoneyCast;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Companies\Models\Organization;
use App\Modules\Identity\Models\User;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Pricing\Models\Coupon;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Table `orders`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $number
 * @property string $organization_id
 * @property string $placed_by
 * @property string $status
 * @property string $currency
 * @property Money $subtotal
 * @property Money $discount_total
 * @property Money $tax_total
 * @property Money $total
 * @property string|null $coupon_id
 * @property string $idempotency_key
 * @property int|null $fraud_score
 * @property string|null $ip
 * @property string|null $user_agent
 * @property CarbonImmutable|null $placed_at
 * @property string|null $cart_id
 * @property string|null $coupon_code
 * @property string|null $country
 * @property array<string, mixed> $contact
 * @property array<string, mixed>|null $company
 * @property array<string, mixed> $billing_address
 * @property string|null $payment_method
 * @property string $terms_version
 * @property CarbonImmutable $terms_accepted_at
 * @property Money $renewal_total
 * @property CarbonImmutable|null $payment_due_at
 * @property CarbonImmutable|null $paid_at
 * @property CarbonImmutable|null $activated_at
 * @property CarbonImmutable|null $cancelled_at
 * @property string|null $cancel_reason
 * @property CarbonImmutable|null $held_at
 * @property string|null $hold_reason
 * @property string|null $held_by
 * @property array<string, mixed>|null $tracking
 */
class Order extends Model
{
    use Auditable;

    protected $table = 'orders';

    /** @var list<string> */
    protected $fillable = ['number', 'organization_id', 'placed_by', 'status', 'currency', 'subtotal', 'discount_total', 'tax_total', 'total', 'coupon_id', 'idempotency_key', 'fraud_score', 'ip', 'user_agent', 'placed_at',
        'cart_id', 'coupon_code', 'country', 'contact', 'company', 'billing_address', 'payment_method', 'terms_version', 'terms_accepted_at', 'renewal_total',
        'payment_due_at', 'paid_at', 'activated_at', 'cancelled_at', 'cancel_reason', 'held_at', 'hold_reason', 'held_by', 'tracking'];

    protected function casts(): array
    {
        return [
            'subtotal' => MoneyCast::class.':currency',
            'discount_total' => MoneyCast::class.':currency',
            'tax_total' => MoneyCast::class.':currency',
            'total' => MoneyCast::class.':currency',
            'fraud_score' => 'integer',
            'placed_at' => 'immutable_datetime',
            'renewal_total' => MoneyCast::class.':currency',
            'contact' => 'array',
            'company' => 'array',
            'billing_address' => 'array',
            'terms_accepted_at' => 'immutable_datetime',
            'tracking' => 'array',
            'payment_due_at' => 'immutable_datetime',
            'paid_at' => 'immutable_datetime',
            'activated_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'held_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    /** @return BelongsTo<User, $this> */
    public function placedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'placed_by');
    }

    /** @return BelongsTo<Currency, $this> */
    public function currencyModel(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency', 'code');
    }

    /** @return BelongsTo<Coupon, $this> */
    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class, 'coupon_id');
    }

    /** @return HasMany<OrderItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class, 'order_id');
    }

    /** @return HasMany<OrderStatusHistory, $this> */
    public function statusHistory(): HasMany
    {
        return $this->hasMany(OrderStatusHistory::class, 'order_id');
    }

    /** @return HasMany<OrderEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(OrderEvent::class, 'order_id');
    }

    /** @return HasMany<Payment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class, 'order_id');
    }

    /** @return HasOne<Invoice, $this> */
    public function invoice(): HasOne
    {
        return $this->hasOne(Invoice::class, 'order_id')->latestOfMany();
    }

    /** @return HasMany<Refund, $this> */
    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class, 'order_id');
    }

    /** @return HasMany<CouponRedemption, $this> */
    public function couponRedemptions(): HasMany
    {
        return $this->hasMany(CouponRedemption::class, 'order_id');
    }
}

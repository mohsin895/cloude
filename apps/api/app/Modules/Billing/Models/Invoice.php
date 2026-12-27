<?php

declare(strict_types=1);

namespace App\Modules\Billing\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use App\Core\Reference\Currency;
use App\Core\Support\Money\MoneyCast;
use App\Modules\Companies\Models\Organization;
use App\Modules\Orders\Models\Order;
use App\Modules\Subscriptions\Models\Subscription;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Table `invoices`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $billing_entity_id
 * @property string $organization_id
 * @property string|null $number
 * @property string $status
 * @property string $currency
 * @property string|null $fx_rate
 * @property Money $subtotal
 * @property Money $tax_total
 * @property Money $total
 * @property Money $amount_paid
 * @property string|null $order_id
 * @property string|null $subscription_id
 * @property array<array-key, mixed>|null $billing_address
 * @property CarbonImmutable|null $issued_at
 * @property CarbonImmutable|null $due_at
 * @property CarbonImmutable|null $paid_at
 * @property CarbonImmutable|null $voided_at
 * @property string|null $pdf_path
 * @property string $kind
 * @property string|null $idempotency_key
 * @property Money $amount_credited
 * @property array<string, mixed>|null $customer
 * @property string|null $notes
 * @property CarbonImmutable|null $period_start
 * @property CarbonImmutable|null $period_end
 * @property CarbonImmutable|null $sent_at
 * @property string|null $reporting_currency
 * @property string|null $recurring_template_id
 * @property string|null $created_by
 */
class Invoice extends Model
{
    use Auditable;

    protected $table = 'invoices';

    /** @var list<string> */
    protected $fillable = ['billing_entity_id', 'organization_id', 'number', 'status', 'currency', 'fx_rate', 'subtotal', 'tax_total', 'total', 'amount_paid', 'order_id', 'subscription_id', 'billing_address', 'issued_at', 'due_at', 'paid_at', 'voided_at', 'pdf_path',
        'kind', 'idempotency_key', 'amount_credited', 'customer', 'notes', 'period_start', 'period_end', 'sent_at', 'reporting_currency', 'recurring_template_id', 'created_by'];

    protected function casts(): array
    {
        return [
            'fx_rate' => 'decimal:8',
            'subtotal' => MoneyCast::class.':currency',
            'tax_total' => MoneyCast::class.':currency',
            'total' => MoneyCast::class.':currency',
            'amount_paid' => MoneyCast::class.':currency',
            'amount_credited' => MoneyCast::class.':currency',
            'customer' => 'array',
            'period_start' => 'immutable_datetime',
            'period_end' => 'immutable_datetime',
            'sent_at' => 'immutable_datetime',
            'billing_address' => 'array',
            'issued_at' => 'immutable_datetime',
            'due_at' => 'immutable_datetime',
            'paid_at' => 'immutable_datetime',
            'voided_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<BillingEntity, $this> */
    public function billingEntity(): BelongsTo
    {
        return $this->belongsTo(BillingEntity::class, 'billing_entity_id');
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

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    /** @return BelongsTo<Subscription, $this> */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class, 'subscription_id');
    }

    /** @return HasMany<InvoiceLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(InvoiceLine::class, 'invoice_id');
    }

    /** @return HasMany<CreditNote, $this> */
    public function creditNotes(): HasMany
    {
        return $this->hasMany(CreditNote::class, 'invoice_id');
    }
}

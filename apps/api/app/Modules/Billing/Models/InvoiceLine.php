<?php

declare(strict_types=1);

namespace App\Modules\Billing\Models;

use App\Core\Database\Model;
use App\Core\Reference\Currency;
use App\Core\Support\Money\MoneyCast;
use App\Modules\Provisioning\Models\Service;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `invoice_lines`.
 *
 * @property string $id
 * @property string $kind
 * @property string|null $subscription_id
 * @property string|null $tax_name
 * @property bool $tax_inclusive
 * @property string|null $revenue_account
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $invoice_id
 * @property string|null $service_id
 * @property string $description
 * @property CarbonImmutable|null $period_start
 * @property CarbonImmutable|null $period_end
 * @property string $quantity
 * @property string $currency
 * @property Money $unit_amount
 * @property string $tax_rate_percent
 * @property Money $tax_amount
 * @property Money $total
 */
class InvoiceLine extends Model
{
    protected $table = 'invoice_lines';

    /** @var list<string> */
    protected $fillable = ['invoice_id', 'service_id', 'description', 'period_start', 'period_end', 'quantity', 'currency', 'unit_amount', 'tax_rate_percent', 'tax_amount', 'total', 'kind', 'subscription_id', 'tax_name', 'tax_inclusive', 'revenue_account'];

    protected function casts(): array
    {
        return [
            'period_start' => 'immutable_datetime',
            'period_end' => 'immutable_datetime',
            'quantity' => 'decimal:4',
            'unit_amount' => MoneyCast::class.':currency',
            'tax_rate_percent' => 'decimal:4',
            'tax_amount' => MoneyCast::class.':currency',
            'total' => MoneyCast::class.':currency',
            'tax_inclusive' => 'boolean',
        ];
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'invoice_id');
    }

    /** @return BelongsTo<Service, $this> */
    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class, 'service_id');
    }

    /** @return BelongsTo<Currency, $this> */
    public function currencyModel(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency', 'code');
    }
}

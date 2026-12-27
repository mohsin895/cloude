<?php

declare(strict_types=1);

namespace App\Modules\Management\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Table `quotations`.
 *
 * @property string $id
 * @property string $number
 * @property string $organization_id
 * @property string|null $quote_request_id
 * @property string $title
 * @property string $currency
 * @property string $status
 * @property CarbonInterface|null $valid_until
 * @property string|null $terms
 * @property string|null $internal_notes
 * @property string $subtotal
 * @property string $discount_total
 * @property string $total
 * @property string $created_by
 * @property string|null $approval_request_id
 * @property string|null $invoice_id
 * @property CarbonImmutable|null $sent_at
 * @property CarbonImmutable|null $responded_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class Quotation extends Model
{
    use Auditable;

    protected $table = 'quotations';

    /** @var list<string> */
    protected $fillable = ['number', 'organization_id', 'quote_request_id', 'title', 'currency', 'status', 'valid_until', 'terms', 'internal_notes', 'subtotal', 'discount_total', 'total', 'created_by', 'approval_request_id', 'invoice_id', 'sent_at', 'responded_at'];

    protected function casts(): array
    {
        return ['valid_until' => 'date', 'sent_at' => 'immutable_datetime', 'responded_at' => 'immutable_datetime'];
    }

    /** @return HasMany<QuotationLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(QuotationLine::class);
    }
}

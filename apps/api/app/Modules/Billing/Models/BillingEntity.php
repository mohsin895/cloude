<?php

declare(strict_types=1);

namespace App\Modules\Billing\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Table `billing_entities`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $name
 * @property string $legal_name
 * @property string|null $tax_number
 * @property string $country_code
 * @property array<array-key, mixed> $address
 * @property string $invoice_prefix
 * @property bool $active
 */
class BillingEntity extends Model
{
    use Auditable;

    protected $table = 'billing_entities';

    /** @var list<string> */
    protected $fillable = ['name', 'legal_name', 'tax_number', 'country_code', 'address', 'invoice_prefix', 'active'];

    protected function casts(): array
    {
        return [
            'address' => 'array',
            'active' => 'boolean',
        ];
    }

    /** @return HasMany<InvoiceSequence, $this> */
    public function invoiceSequences(): HasMany
    {
        return $this->hasMany(InvoiceSequence::class, 'billing_entity_id');
    }

    /** @return HasMany<Invoice, $this> */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class, 'billing_entity_id');
    }
}

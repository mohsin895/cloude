<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `quote_requests`.
 *
 * @property string $id
 * @property string $number
 * @property string|null $organization_id
 * @property string|null $user_id
 * @property string $contact_name
 * @property string $contact_email
 * @property string|null $company
 * @property string|null $phone
 * @property string|null $product_id
 * @property string|null $plan_id
 * @property array<string, mixed>|null $configuration
 * @property string $requirements
 * @property string $currency
 * @property string $status
 * @property string|null $quoted_setup
 * @property string|null $quoted_recurring
 * @property string|null $quoted_cycle
 * @property string|null $quoted_terms
 * @property CarbonImmutable|null $valid_until
 * @property string|null $quoted_by
 * @property CarbonImmutable|null $quoted_at
 * @property CarbonImmutable|null $responded_at
 * @property string|null $ip_address
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class QuoteRequest extends Model
{
    use Auditable;

    protected $table = 'quote_requests';

    /** @var list<string> */
    protected $fillable = ['number', 'organization_id', 'user_id', 'contact_name', 'contact_email', 'company', 'phone', 'product_id', 'plan_id', 'configuration', 'requirements', 'currency', 'status', 'quoted_setup', 'quoted_recurring', 'quoted_cycle', 'quoted_terms', 'valid_until', 'quoted_by', 'quoted_at', 'responded_at', 'ip_address'];

    protected function casts(): array
    {
        return [
            'configuration' => 'array',
            'quoted_setup' => 'decimal:4',
            'quoted_recurring' => 'decimal:4',
            'valid_until' => 'immutable_datetime',
            'quoted_at' => 'immutable_datetime',
            'responded_at' => 'immutable_datetime',
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Pricing\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `exchange_rates`.
 *
 * @property string $id
 * @property string|null $entered_by
 * @property string|null $note
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $base_currency
 * @property string $quote_currency
 * @property string $rate
 * @property string $source
 * @property CarbonImmutable $fetched_at
 */
class ExchangeRate extends Model
{
    protected $table = 'exchange_rates';

    /** @var list<string> */
    protected $fillable = ['base_currency', 'quote_currency', 'rate', 'source', 'fetched_at', 'entered_by', 'note'];

    protected function casts(): array
    {
        return [
            'rate' => 'decimal:8',
            'fetched_at' => 'immutable_datetime',
        ];
    }
}

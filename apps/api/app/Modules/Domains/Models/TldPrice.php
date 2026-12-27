<?php

declare(strict_types=1);

namespace App\Modules\Domains\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use App\Core\Reference\Currency;
use App\Core\Support\Money\MoneyCast;
use App\Core\Website\RevalidatesWebsite;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `tld_prices`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $tld_id
 * @property string $currency
 * @property string $action
 * @property int $years
 * @property Money $amount
 * @property Money|null $cost
 * @property bool $promo
 */
class TldPrice extends Model
{
    use Auditable, RevalidatesWebsite;

    protected $table = 'tld_prices';

    /** @var list<string> */
    protected $fillable = ['tld_id', 'currency', 'action', 'years', 'amount', 'cost', 'promo'];

    protected function casts(): array
    {
        return [
            'years' => 'integer',
            'amount' => MoneyCast::class.':currency',
            'cost' => MoneyCast::class.':currency',
            'promo' => 'boolean',
        ];
    }

    /** @return BelongsTo<Tld, $this> */
    public function tld(): BelongsTo
    {
        return $this->belongsTo(Tld::class, 'tld_id');
    }

    /** @return BelongsTo<Currency, $this> */
    public function currencyModel(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency', 'code');
    }

    /** @return list<string> */
    public function websiteCacheTags(): array
    {
        return ['catalog', 'tlds'];
    }
}

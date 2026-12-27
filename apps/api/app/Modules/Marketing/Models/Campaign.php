<?php

declare(strict_types=1);

namespace App\Modules\Marketing\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use App\Core\Reference\Currency;
use App\Core\Support\Money\MoneyCast;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Table `campaigns`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $slug
 * @property string $name
 * @property string $channel
 * @property CarbonImmutable|null $starts_at
 * @property CarbonImmutable|null $ends_at
 * @property string|null $currency
 * @property Money|null $budget
 */
class Campaign extends Model
{
    use Auditable;

    protected $table = 'campaigns';

    /** @var list<string> */
    protected $fillable = ['slug', 'name', 'channel', 'starts_at', 'ends_at', 'currency', 'budget'];

    protected function casts(): array
    {
        return [
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'budget' => MoneyCast::class.':currency',
        ];
    }

    /** @return BelongsTo<Currency, $this> */
    public function currencyModel(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency', 'code');
    }

    /** @return HasMany<AttributionTouch, $this> */
    public function attributionTouches(): HasMany
    {
        return $this->hasMany(AttributionTouch::class, 'campaign_id');
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Orders\Models;

use App\Core\Database\Model;
use App\Core\Reference\Currency;
use App\Modules\Companies\Models\Organization;
use App\Modules\Identity\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Table `carts`.
 *
 * @property string $id
 * @property string $status
 * @property string|null $coupon_code
 * @property string|null $country
 * @property CarbonImmutable|null $last_activity_at
 * @property CarbonImmutable|null $reminded_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string|null $organization_id
 * @property string|null $user_id
 * @property string|null $session_token_hash
 * @property string $currency
 * @property CarbonImmutable $expires_at
 */
class Cart extends Model
{
    protected $table = 'carts';

    /** @var list<string> */
    protected $fillable = ['organization_id', 'user_id', 'session_token_hash', 'currency', 'expires_at', 'status', 'coupon_code', 'country', 'last_activity_at', 'reminded_at'];

    /** @var list<string> */
    protected $hidden = ['session_token_hash'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'immutable_datetime',
            'last_activity_at' => 'immutable_datetime',
            'reminded_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<Currency, $this> */
    public function currencyModel(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency', 'code');
    }

    /** @return HasMany<CartItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(CartItem::class, 'cart_id');
    }
}

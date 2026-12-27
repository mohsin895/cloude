<?php

declare(strict_types=1);

namespace App\Modules\Customers\Models;

use App\Core\Database\Model;
use App\Modules\Identity\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `customer_profiles`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $user_id
 * @property CarbonImmutable|null $phone_verified_at
 * @property bool $marketing_consent
 * @property CarbonImmutable|null $marketing_consent_at
 * @property string|null $signup_source
 * @property array<array-key, mixed>|null $signup_utm
 */
class CustomerProfile extends Model
{
    protected $table = 'customer_profiles';

    /** @var list<string> */
    protected $fillable = ['user_id', 'phone_verified_at', 'marketing_consent', 'marketing_consent_at', 'signup_source', 'signup_utm'];

    protected function casts(): array
    {
        return [
            'phone_verified_at' => 'immutable_datetime',
            'marketing_consent' => 'boolean',
            'marketing_consent_at' => 'immutable_datetime',
            'signup_utm' => 'array',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Identity\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * A browser or app a customer or staff member signs in from. Identified by a random device id that the
 * website keeps in an httpOnly cookie; only an HMAC of it is stored.
 *
 * @property string $id
 * @property string $owner_type
 * @property string $owner_id
 * @property string $device_hash
 * @property string $label
 * @property string|null $browser
 * @property string|null $platform
 * @property CarbonImmutable $first_seen_at
 * @property CarbonImmutable $last_seen_at
 * @property string|null $last_ip
 * @property CarbonImmutable|null $trusted_until
 * @property CarbonImmutable|null $revoked_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class UserDevice extends Model
{
    protected $table = 'user_devices';

    protected $fillable = ['owner_type', 'owner_id', 'device_hash', 'label', 'browser', 'platform', 'first_seen_at', 'last_seen_at', 'last_ip', 'trusted_until', 'revoked_at'];

    protected $hidden = ['device_hash'];

    protected function casts(): array
    {
        return [
            'first_seen_at' => 'immutable_datetime',
            'last_seen_at' => 'immutable_datetime',
            'trusted_until' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
        ];
    }

    /** @return MorphTo<\Illuminate\Database\Eloquent\Model, $this> */
    public function owner(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return HasMany<AccessToken, $this> */
    public function tokens(): HasMany
    {
        return $this->hasMany(AccessToken::class, 'user_device_id');
    }

    public function isTrusted(): bool
    {
        return $this->revoked_at === null && $this->trusted_until !== null && $this->trusted_until->isFuture();
    }
}

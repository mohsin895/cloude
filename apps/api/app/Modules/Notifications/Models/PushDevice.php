<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `push_devices`.
 *
 * @property string $id
 * @property string $user_id
 * @property string $token_hash
 * @property string $token
 * @property string $platform
 * @property string|null $label
 * @property CarbonImmutable|null $last_seen_at
 * @property CarbonImmutable|null $revoked_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class PushDevice extends Model
{
    protected $table = 'push_devices';

    /** @var list<string> */
    protected $fillable = ['user_id', 'token_hash', 'token', 'platform', 'label', 'last_seen_at', 'revoked_at'];

    protected function casts(): array
    {
        return [
            'token' => 'encrypted',
            'last_seen_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
        ];
    }
}

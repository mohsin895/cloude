<?php

declare(strict_types=1);

namespace App\Modules\Status\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `status_subscribers`.
 *
 * @property string $id
 * @property string $email
 * @property string $confirm_token_hash
 * @property string $unsubscribe_token_hash
 * @property CarbonImmutable|null $confirmed_at
 * @property CarbonImmutable|null $unsubscribed_at
 * @property string|null $signup_ip
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class StatusSubscriber extends Model
{
    protected $table = 'status_subscribers';

    /** @var list<string> */
    protected $fillable = ['email', 'confirm_token_hash', 'unsubscribe_token_hash', 'confirmed_at', 'unsubscribed_at', 'signup_ip'];

    protected function casts(): array
    {
        return [
            'confirmed_at' => 'immutable_datetime',
            'unsubscribed_at' => 'immutable_datetime',
        ];
    }
}

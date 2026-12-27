<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `whatsapp_opt_ins`.
 *
 * @property string $id
 * @property string $user_id
 * @property string $phone
 * @property string $status
 * @property string|null $code_hash
 * @property CarbonImmutable|null $code_expires_at
 * @property int $code_attempts
 * @property CarbonImmutable|null $confirmed_at
 * @property CarbonImmutable|null $revoked_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class WhatsappOptIn extends Model
{
    protected $table = 'whatsapp_opt_ins';

    /** @var list<string> */
    protected $fillable = ['user_id', 'phone', 'status', 'code_hash', 'code_expires_at', 'code_attempts', 'confirmed_at', 'revoked_at'];

    protected function casts(): array
    {
        return [
            'code_expires_at' => 'immutable_datetime',
            'confirmed_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
            'code_attempts' => 'integer',
        ];
    }
}

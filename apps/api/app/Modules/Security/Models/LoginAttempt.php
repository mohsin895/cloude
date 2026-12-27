<?php

declare(strict_types=1);

namespace App\Modules\Security\Models;

use App\Core\Database\Concerns\AppendOnly;
use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `login_attempts`.
 *
 * @property string $id
 * @property string $guard
 * @property string $email
 * @property string $ip
 * @property string|null $user_agent
 * @property bool $succeeded
 * @property string|null $failure_reason
 * @property CarbonImmutable $attempted_at
 */
class LoginAttempt extends Model
{
    use AppendOnly;

    protected $table = 'login_attempts';

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = ['guard', 'email', 'ip', 'user_agent', 'succeeded', 'failure_reason', 'attempted_at'];

    protected function casts(): array
    {
        return [
            'succeeded' => 'boolean',
            'attempted_at' => 'immutable_datetime',
        ];
    }
}

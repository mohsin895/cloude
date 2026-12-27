<?php

declare(strict_types=1);

namespace App\Modules\Identity\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An external identity (Google, GitHub, …) linked to a customer account.
 *
 * @property string $id
 * @property string $user_id
 * @property string $provider
 * @property string $provider_user_id
 * @property string|null $email
 * @property bool $email_verified
 * @property string|null $display_name
 * @property CarbonImmutable|null $last_used_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class SocialAccount extends Model
{
    use Auditable;

    protected $table = 'social_accounts';

    protected $fillable = ['user_id', 'provider', 'provider_user_id', 'email', 'email_verified', 'display_name', 'last_used_at'];

    protected function casts(): array
    {
        return ['email_verified' => 'boolean', 'last_used_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

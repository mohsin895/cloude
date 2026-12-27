<?php

declare(strict_types=1);

namespace App\Modules\Companies\Models;

use App\Core\Database\Model;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `organization_invitations`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $organization_id
 * @property string $email
 * @property string $role_id
 * @property string $token_hash
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $accepted_at
 * @property string|null $invited_by
 * @property string|null $accepted_by
 * @property CarbonImmutable|null $revoked_at
 * @property CarbonImmutable|null $last_sent_at
 * @property int $send_count
 */
class OrganizationInvitation extends Model
{
    protected $table = 'organization_invitations';

    /** @var list<string> */
    protected $fillable = ['organization_id', 'email', 'role_id', 'token_hash', 'expires_at', 'accepted_at', 'invited_by', 'accepted_by', 'revoked_at', 'last_sent_at', 'send_count'];

    /** @var list<string> */
    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'immutable_datetime',
            'accepted_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
            'last_sent_at' => 'immutable_datetime',
            'send_count' => 'integer',
        ];
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    /** @return BelongsTo<Role, $this> */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'role_id');
    }

    /** @return BelongsTo<User, $this> */
    public function invitedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Companies\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `organization_members`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $organization_id
 * @property string $user_id
 * @property string $role_id
 * @property string|null $invited_by
 */
class OrganizationMember extends Model
{
    use Auditable;

    protected $table = 'organization_members';

    /** @var list<string> */
    protected $fillable = ['organization_id', 'user_id', 'role_id', 'invited_by'];

    protected function casts(): array
    {
        return [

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

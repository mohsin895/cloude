<?php

declare(strict_types=1);

namespace App\Modules\Identity\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\AuthModel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

/**
 * Table `staff_users`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $name
 * @property string $email
 * @property string $password
 * @property string $status
 * @property string|null $mfa_secret
 * @property CarbonImmutable|null $mfa_enabled_at
 * @property string|null $timezone
 * @property CarbonImmutable|null $last_login_at
 * @property string|null $last_login_ip
 * @property string|null $remember_token
 * @property bool $has_password
 * @property CarbonImmutable|null $password_changed_at
 * @property CarbonImmutable|null $locked_until
 * @property CarbonImmutable|null $failures_reset_at
 * @property list<string>|null $allowed_ips
 */
class StaffUser extends AuthModel
{
    use Auditable, HasApiTokens, Notifiable;

    /** @var list<string> Login bookkeeping is recorded in login_attempts, not the audit trail. */
    protected array $auditExclude = ['last_login_at', 'last_login_ip', 'remember_token', 'updated_at'];

    protected $table = 'staff_users';

    /** @var list<string> */
    protected $fillable = ['name', 'email', 'password', 'status', 'mfa_secret', 'mfa_enabled_at', 'timezone', 'last_login_at', 'last_login_ip', 'remember_token', 'has_password', 'password_changed_at', 'locked_until', 'failures_reset_at', 'allowed_ips'];

    /** @var list<string> */
    protected $hidden = ['password', 'remember_token', 'mfa_secret'];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'mfa_secret' => 'encrypted',
            'mfa_enabled_at' => 'immutable_datetime',
            'has_password' => 'boolean',
            'password_changed_at' => 'immutable_datetime',
            'locked_until' => 'immutable_datetime',
            'failures_reset_at' => 'immutable_datetime',
            'allowed_ips' => 'array',
            'last_login_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsToMany<Role, $this> */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'staff_role')->withTimestamps();
    }

    public function hasMfaEnabled(): bool
    {
        return $this->mfa_enabled_at !== null && $this->mfa_secret !== null;
    }

    /** Permission check across all assigned roles; memoised per model instance. */
    public function hasPermission(string $permission): bool
    {
        $this->permissionCache ??= $this->roles()->with('permissions')->get()
            ->flatMap(fn (Role $role) => $role->permissions->pluck('name'))
            ->unique()->values()->all();

        return in_array($permission, $this->permissionCache, true);
    }

    /** @var list<string>|null */
    private ?array $permissionCache = null;
}

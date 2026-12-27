<?php

declare(strict_types=1);

namespace App\Modules\Identity\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\AuthModel;
use App\Modules\Companies\Models\Organization;
use App\Modules\Companies\Models\OrganizationMember;
use App\Modules\Customers\Models\CustomerProfile;
use App\Modules\Identity\Notifications\VerifyEmailAddress;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

/**
 * Table `users`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $name
 * @property string $email
 * @property CarbonImmutable|null $email_verified_at
 * @property string $password
 * @property string|null $phone
 * @property string|null $country_code
 * @property string $locale
 * @property string|null $timezone
 * @property string $status
 * @property string|null $mfa_secret
 * @property CarbonImmutable|null $mfa_enabled_at
 * @property CarbonImmutable|null $last_login_at
 * @property string|null $last_login_ip
 * @property string|null $remember_token
 * @property bool $has_password
 * @property CarbonImmutable|null $password_changed_at
 * @property CarbonImmutable|null $locked_until
 * @property CarbonImmutable|null $failures_reset_at
 */
class User extends AuthModel implements MustVerifyEmail
{
    use Auditable, HasApiTokens, Notifiable;

    /** @var list<string> Login bookkeeping is recorded in login_attempts, not the audit trail. */
    protected array $auditExclude = ['last_login_at', 'last_login_ip', 'remember_token', 'updated_at'];

    protected $table = 'users';

    /** @var list<string> */
    protected $fillable = ['name', 'email', 'email_verified_at', 'password', 'phone', 'country_code', 'locale', 'timezone', 'status', 'mfa_secret', 'mfa_enabled_at', 'last_login_at', 'last_login_ip', 'remember_token', 'has_password', 'password_changed_at', 'locked_until', 'failures_reset_at'];

    /** @var list<string> */
    protected $hidden = ['password', 'remember_token', 'mfa_secret'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'immutable_datetime',
            'password' => 'hashed',
            'mfa_secret' => 'encrypted',
            'mfa_enabled_at' => 'immutable_datetime',
            'has_password' => 'boolean',
            'password_changed_at' => 'immutable_datetime',
            'locked_until' => 'immutable_datetime',
            'failures_reset_at' => 'immutable_datetime',
            'last_login_at' => 'immutable_datetime',
        ];
    }

    /** @return HasMany<OrganizationMember, $this> */
    public function memberships(): HasMany
    {
        return $this->hasMany(OrganizationMember::class, 'user_id');
    }

    /** @return BelongsToMany<Organization, $this> */
    public function organizations(): BelongsToMany
    {
        return $this->belongsToMany(Organization::class, 'organization_members')->withPivot('role_id')->withTimestamps();
    }

    /** @return HasOne<CustomerProfile, $this> */
    public function profile(): HasOne
    {
        return $this->hasOne(CustomerProfile::class);
    }

    /** @return HasMany<SocialAccount, $this> */
    public function socialAccounts(): HasMany
    {
        return $this->hasMany(SocialAccount::class);
    }

    public function hasMfaEnabled(): bool
    {
        return $this->mfa_enabled_at !== null && $this->mfa_secret !== null;
    }

    /** Verification links open the customer portal (see EmailVerificationLink). */
    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new VerifyEmailAddress);
    }
}

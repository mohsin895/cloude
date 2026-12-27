<?php

declare(strict_types=1);

namespace App\Modules\Identity\Models;

use App\Modules\Companies\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * A Sanctum token is a session (kind "session": a signed-in browser) or an organisation-scoped API
 * token (kind "api"). Only the SHA-256 of the token is stored.
 *
 * @property int $id
 * @property string $tokenable_type
 * @property string $tokenable_id
 * @property string $name
 * @property list<string> $abilities
 * @property string $kind
 * @property string|null $auth_method
 * @property string|null $user_device_id
 * @property string|null $organization_id
 * @property string|null $ip_address
 * @property string|null $last_ip
 * @property string|null $user_agent
 * @property bool $mfa_verified
 * @property string $environment
 * @property int|null $rate_limit_per_minute
 * @property list<string>|null $ip_allowlist
 * @property string|null $oauth_client_id
 * @property CarbonImmutable|null $last_used_at
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable|null $created_at
 * @property-read UserDevice|null $device
 */
class AccessToken extends PersonalAccessToken
{
    protected $table = 'personal_access_tokens';

    protected $dateFormat = 'Y-m-d H:i:sP';

    protected $fillable = ['name', 'token', 'abilities', 'expires_at', 'kind', 'auth_method', 'user_device_id', 'organization_id', 'ip_address', 'last_ip', 'user_agent', 'mfa_verified', 'environment', 'rate_limit_per_minute', 'ip_allowlist', 'oauth_client_id'];

    protected function casts(): array
    {
        return [
            'abilities' => 'json', 'ip_allowlist' => 'array',
            'last_used_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'mfa_verified' => 'boolean',
        ];
    }

    /** @return BelongsTo<UserDevice, $this> */
    public function device(): BelongsTo
    {
        return $this->belongsTo(UserDevice::class, 'user_device_id');
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** Organisation permissions this token is limited to (API tokens); null = not limited. */
    public function scopes(): ?array
    {
        $scopes = array_values(array_map(fn ($a) => substr($a, 6), array_filter($this->abilities ?? [], fn ($a) => str_starts_with($a, 'scope:'))));

        return in_array($this->kind, ['api', 'oauth'], true) ? $scopes : null;
    }
}

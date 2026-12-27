<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `oauth_refresh_tokens`.
 *
 * @property string $id
 * @property string $token_hash
 * @property string $client_id
 * @property string $user_id
 * @property string $organization_id
 * @property list<string> $scopes
 * @property int|null $access_token_id
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $used_at
 * @property CarbonImmutable|null $revoked_at
 * @property CarbonImmutable|null $created_at
 */
class OauthRefreshToken extends Model
{
    public $timestamps = false;

    protected $table = 'oauth_refresh_tokens';

    /** @var list<string> */
    protected $fillable = ['token_hash', 'client_id', 'user_id', 'organization_id', 'scopes', 'access_token_id', 'expires_at', 'used_at', 'revoked_at', 'created_at'];

    /** @var list<string> */
    protected $hidden = [];

    protected function casts(): array
    {
        return ['scopes' => 'array', 'expires_at' => 'immutable_datetime', 'used_at' => 'immutable_datetime', 'revoked_at' => 'immutable_datetime'];
    }
}

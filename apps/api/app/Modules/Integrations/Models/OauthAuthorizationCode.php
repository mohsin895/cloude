<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `oauth_authorization_codes`.
 *
 * @property string $id
 * @property string $code_hash
 * @property string $client_id
 * @property string $user_id
 * @property string $organization_id
 * @property list<string> $scopes
 * @property string $redirect_uri
 * @property string $code_challenge
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $used_at
 * @property CarbonImmutable|null $created_at
 */
class OauthAuthorizationCode extends Model
{
    public $timestamps = false;

    protected $table = 'oauth_authorization_codes';

    /** @var list<string> */
    protected $fillable = ['code_hash', 'client_id', 'user_id', 'organization_id', 'scopes', 'redirect_uri', 'code_challenge', 'expires_at', 'used_at', 'created_at'];

    /** @var list<string> */
    protected $hidden = [];

    protected function casts(): array
    {
        return ['scopes' => 'array', 'expires_at' => 'immutable_datetime', 'used_at' => 'immutable_datetime'];
    }
}

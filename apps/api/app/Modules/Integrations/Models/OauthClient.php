<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `oauth_clients`.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $name
 * @property string|null $description
 * @property string $client_id
 * @property string|null $secret_hash
 * @property list<string> $redirect_uris
 * @property list<string> $scopes
 * @property string|null $created_by
 * @property CarbonImmutable|null $revoked_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class OauthClient extends Model
{
    use Auditable;

    /** @var list<string> */
    protected array $auditExclude = ['secret_hash'];

    protected $table = 'oauth_clients';

    /** @var list<string> */
    protected $fillable = ['organization_id', 'name', 'description', 'client_id', 'secret_hash', 'redirect_uris', 'scopes', 'created_by', 'revoked_at'];

    /** @var list<string> */
    protected $hidden = ['secret_hash'];

    protected function casts(): array
    {
        return ['redirect_uris' => 'array', 'scopes' => 'array', 'revoked_at' => 'immutable_datetime'];
    }
}

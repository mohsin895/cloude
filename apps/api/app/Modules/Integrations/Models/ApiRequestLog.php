<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `api_request_logs`.
 *
 * @property string $id
 * @property int|null $token_id
 * @property string|null $organization_id
 * @property string $kind
 * @property string $environment
 * @property string $method
 * @property string $route
 * @property int $status
 * @property int $duration_ms
 * @property string|null $ip
 * @property string|null $user_agent
 * @property string|null $error_code
 * @property CarbonImmutable|null $created_at
 */
class ApiRequestLog extends Model
{
    public $timestamps = false;

    protected $table = 'api_request_logs';

    /** @var list<string> */
    protected $fillable = ['token_id', 'organization_id', 'kind', 'environment', 'method', 'route', 'status', 'duration_ms', 'ip', 'user_agent', 'error_code', 'created_at'];

    /** @var list<string> */
    protected $hidden = [];

    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime'];
    }
}

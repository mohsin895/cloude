<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `webhook_endpoints`.
 *
 * @property string $id
 * @property string|null $organization_id
 * @property string $url
 * @property string|null $description
 * @property string $secret
 * @property list<string> $events
 * @property bool $enabled
 * @property string|null $disabled_reason
 * @property int $consecutive_failures
 * @property CarbonImmutable|null $last_success_at
 * @property CarbonImmutable|null $last_failure_at
 * @property string|null $created_by_type
 * @property string|null $created_by_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class WebhookEndpoint extends Model
{
    use Auditable;

    /** @var list<string> */
    protected array $auditExclude = ['secret'];

    protected $table = 'webhook_endpoints';

    /** @var list<string> */
    protected $fillable = ['organization_id', 'url', 'description', 'secret', 'events', 'enabled', 'disabled_reason', 'consecutive_failures', 'last_success_at', 'last_failure_at', 'created_by_type', 'created_by_id'];

    /** @var list<string> */
    protected $hidden = ['secret'];

    protected function casts(): array
    {
        return ['secret' => 'encrypted', 'events' => 'array', 'enabled' => 'boolean', 'consecutive_failures' => 'integer', 'last_success_at' => 'immutable_datetime', 'last_failure_at' => 'immutable_datetime'];
    }
}

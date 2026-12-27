<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `integration_alerts`.
 *
 * @property string $id
 * @property string|null $connection_id
 * @property string|null $webhook_endpoint_id
 * @property string $kind
 * @property string $severity
 * @property string $message
 * @property string $status
 * @property string $dedupe_key
 * @property CarbonImmutable|null $opened_at
 * @property string|null $acknowledged_by
 * @property CarbonImmutable|null $acknowledged_at
 * @property CarbonImmutable|null $resolved_at
 * @property CarbonImmutable|null $notified_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class IntegrationAlert extends Model
{
    use Auditable;

    protected $table = 'integration_alerts';

    /** @var list<string> */
    protected $fillable = ['connection_id', 'webhook_endpoint_id', 'kind', 'severity', 'message', 'status', 'dedupe_key', 'opened_at', 'acknowledged_by', 'acknowledged_at', 'resolved_at', 'notified_at'];

    /** @var list<string> */
    protected $hidden = [];

    protected function casts(): array
    {
        return ['opened_at' => 'immutable_datetime', 'acknowledged_at' => 'immutable_datetime', 'resolved_at' => 'immutable_datetime', 'notified_at' => 'immutable_datetime'];
    }
}

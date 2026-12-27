<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `integration_logs`.
 *
 * @property string $id
 * @property string|null $connection_id
 * @property string|null $provider_id
 * @property string $direction
 * @property string $event
 * @property string $level
 * @property int|null $status_code
 * @property int|null $duration_ms
 * @property string|null $message
 * @property array<string, mixed>|null $context
 * @property CarbonImmutable|null $created_at
 */
class IntegrationLog extends Model
{
    public $timestamps = false;

    protected $table = 'integration_logs';

    /** @var list<string> */
    protected $fillable = ['connection_id', 'provider_id', 'direction', 'event', 'level', 'status_code', 'duration_ms', 'message', 'context', 'created_at'];

    /** @var list<string> */
    protected $hidden = [];

    protected function casts(): array
    {
        return ['context' => 'array', 'created_at' => 'immutable_datetime'];
    }
}

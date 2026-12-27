<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `integration_health_checks`.
 *
 * @property string $id
 * @property string $connection_id
 * @property bool $ok
 * @property int|null $status_code
 * @property int|null $latency_ms
 * @property string|null $message
 * @property CarbonImmutable|null $checked_at
 */
class IntegrationHealthCheck extends Model
{
    public $timestamps = false;

    protected $table = 'integration_health_checks';

    /** @var list<string> */
    protected $fillable = ['connection_id', 'ok', 'status_code', 'latency_ms', 'message', 'checked_at'];

    /** @var list<string> */
    protected $hidden = [];

    protected function casts(): array
    {
        return ['ok' => 'boolean', 'checked_at' => 'immutable_datetime'];
    }
}

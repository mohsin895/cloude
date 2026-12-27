<?php

declare(strict_types=1);

namespace App\Modules\Hosting\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `hosting_webhook_events`.
 *
 * @property string $id
 * @property string $hosting_server_id
 * @property string $event_id
 * @property string $type
 * @property string|null $username
 * @property array<string, mixed> $payload
 * @property string $status
 * @property string|null $result
 * @property CarbonImmutable $received_at
 * @property CarbonImmutable|null $processed_at
 */
class HostingWebhookEvent extends Model
{
    protected $table = 'hosting_webhook_events';

    /** @var list<string> */
    protected $fillable = ['hosting_server_id', 'event_id', 'type', 'username', 'payload', 'status', 'result', 'received_at', 'processed_at'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'received_at' => 'immutable_datetime', 'processed_at' => 'immutable_datetime'];
    }
}

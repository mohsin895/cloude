<?php

declare(strict_types=1);

namespace App\Modules\Hosting\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `hosting_operations`: one change at a control panel, queued and retried. `secrets` holds
 * passwords encrypted and is cleared once the operation ends.
 *
 * @property string $id
 * @property string $hosting_server_id
 * @property string|null $hosting_account_id
 * @property string $action
 * @property string $status
 * @property int $attempts
 * @property int $max_attempts
 * @property string $idempotency_key
 * @property array<string, mixed>|null $params
 * @property array<string, string>|null $secrets
 * @property array<string, mixed>|null $result
 * @property string|null $error
 * @property string|null $error_kind
 * @property CarbonImmutable|null $next_attempt_at
 * @property string|null $requested_by_type
 * @property string|null $requested_by_id
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $finished_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class HostingOperation extends Model
{
    protected $table = 'hosting_operations';

    /** @var list<string> */
    protected $fillable = ['hosting_server_id', 'hosting_account_id', 'action', 'status', 'attempts', 'max_attempts', 'idempotency_key', 'params', 'secrets', 'result',
        'error', 'error_kind', 'next_attempt_at', 'requested_by_type', 'requested_by_id', 'started_at', 'finished_at'];

    /** @var list<string> */
    protected $hidden = ['secrets'];

    protected function casts(): array
    {
        return [
            'attempts' => 'integer', 'max_attempts' => 'integer', 'params' => 'array', 'secrets' => 'encrypted:array', 'result' => 'array',
            'next_attempt_at' => 'immutable_datetime', 'started_at' => 'immutable_datetime', 'finished_at' => 'immutable_datetime',
        ];
    }

    public function open(): bool
    {
        return in_array($this->status, ['queued', 'running', 'retrying'], true);
    }
}

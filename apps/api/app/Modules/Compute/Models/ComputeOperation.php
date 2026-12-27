<?php

declare(strict_types=1);

namespace App\Modules\Compute\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `compute_operations`: one change at a provider. `secrets` is encrypted and wiped when the
 * operation ends.
 *
 * @property string $id
 * @property string|null $server_id
 * @property string $provider_account_id
 * @property string $action
 * @property string $status
 * @property string $stage
 * @property bool $exclusive
 * @property int $attempts
 * @property int $max_attempts
 * @property int $polls
 * @property string $idempotency_key
 * @property array<string, mixed>|null $params
 * @property array<string, string>|null $secrets
 * @property array<string, mixed>|null $result
 * @property string|null $provider_task
 * @property string|null $error
 * @property string|null $error_kind
 * @property CarbonImmutable|null $next_attempt_at
 * @property CarbonImmutable|null $deadline_at
 * @property string|null $requested_by_type
 * @property string|null $requested_by_id
 * @property string|null $request_ip
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $finished_at
 * @property CarbonImmutable|null $created_at
 */
class ComputeOperation extends Model
{
    protected $table = 'compute_operations';

    /** @var list<string> */
    protected $fillable = ['server_id', 'provider_account_id', 'action', 'status', 'stage', 'exclusive', 'attempts', 'max_attempts', 'polls', 'idempotency_key', 'params',
        'secrets', 'result', 'provider_task', 'error', 'error_kind', 'next_attempt_at', 'deadline_at', 'requested_by_type', 'requested_by_id', 'request_ip', 'started_at', 'finished_at'];

    /** @var list<string> */
    protected $hidden = ['secrets'];

    protected function casts(): array
    {
        return [
            'exclusive' => 'boolean', 'attempts' => 'integer', 'max_attempts' => 'integer', 'polls' => 'integer', 'params' => 'array', 'secrets' => 'encrypted:array',
            'result' => 'array', 'next_attempt_at' => 'immutable_datetime', 'deadline_at' => 'immutable_datetime', 'started_at' => 'immutable_datetime', 'finished_at' => 'immutable_datetime',
        ];
    }

    public function open(): bool
    {
        return in_array($this->status, ['queued', 'running', 'waiting', 'retrying'], true);
    }
}

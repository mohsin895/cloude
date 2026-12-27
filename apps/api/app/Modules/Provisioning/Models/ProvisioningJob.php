<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Table `provisioning_jobs`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $service_id
 * @property string $action
 * @property string $status
 * @property int $attempts
 * @property string $idempotency_key
 * @property array<array-key, mixed>|null $request
 * @property array<array-key, mixed>|null $response
 * @property string|null $error
 * @property string|null $requested_by_type
 * @property string|null $requested_by_id
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $finished_at
 */
class ProvisioningJob extends Model
{
    protected $table = 'provisioning_jobs';

    /** @var list<string> */
    protected $fillable = ['service_id', 'action', 'status', 'attempts', 'idempotency_key', 'request', 'response', 'error', 'requested_by_type', 'requested_by_id', 'started_at', 'finished_at'];

    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'request' => 'array',
            'response' => 'array',
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Service, $this> */
    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class, 'service_id');
    }

    /** @return MorphTo<\Illuminate\Database\Eloquent\Model, $this> */
    public function requestedBy(): MorphTo
    {
        return $this->morphTo();
    }
}

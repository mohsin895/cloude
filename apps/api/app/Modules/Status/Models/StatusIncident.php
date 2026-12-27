<?php

declare(strict_types=1);

namespace App\Modules\Status\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `status_incidents`.
 *
 * @property string $id
 * @property string $title
 * @property string $kind
 * @property string $status
 * @property string $impact
 * @property bool $published
 * @property CarbonImmutable $started_at
 * @property CarbonImmutable|null $scheduled_end_at
 * @property CarbonImmutable|null $resolved_at
 * @property string|null $created_by
 * @property CarbonImmutable|null $subscribers_notified_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property CarbonImmutable|null $resolution_notified_at
 */
class StatusIncident extends Model
{
    protected $table = 'status_incidents';

    /** @var list<string> */
    protected $fillable = ['title', 'kind', 'status', 'impact', 'published', 'started_at', 'scheduled_end_at', 'resolved_at', 'created_by', 'subscribers_notified_at'];

    protected function casts(): array
    {
        return [
            'published' => 'boolean',
            'started_at' => 'immutable_datetime',
            'scheduled_end_at' => 'immutable_datetime',
            'resolved_at' => 'immutable_datetime',
            'subscribers_notified_at' => 'immutable_datetime',
        ];
    }
}

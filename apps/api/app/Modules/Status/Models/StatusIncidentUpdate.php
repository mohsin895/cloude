<?php

declare(strict_types=1);

namespace App\Modules\Status\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `status_incident_updates`.
 *
 * @property string $id
 * @property string $incident_id
 * @property string $status
 * @property string $body
 * @property string|null $created_by
 * @property CarbonImmutable $created_at
 */
class StatusIncidentUpdate extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'status_incident_updates';

    /** @var list<string> */
    protected $fillable = ['incident_id', 'status', 'body', 'created_by'];
}

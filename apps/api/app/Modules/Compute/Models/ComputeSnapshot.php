<?php

declare(strict_types=1);

namespace App\Modules\Compute\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `compute_snapshots`.
 *
 * @property string $id
 * @property string $server_id
 * @property string $kind
 * @property string $name
 * @property string|null $provider_ref
 * @property string $status
 * @property string|null $size_gb
 * @property CarbonImmutable|null $created_at
 */
class ComputeSnapshot extends Model
{
    protected $table = 'compute_snapshots';

    /** @var list<string> */
    protected $fillable = ['server_id', 'kind', 'name', 'provider_ref', 'status', 'size_gb', 'created_by_type', 'created_by_id'];
}

<?php

declare(strict_types=1);

namespace App\Modules\Compute\Models;

use App\Core\Database\Model;

/**
 * Table `gpu_devices`: one physical GPU (or passthrough mapping) at a provider.
 *
 * @property string $id
 * @property string $provider_account_id
 * @property string $gpu_model_id
 * @property string $node
 * @property string $device_ref
 * @property string $status
 * @property string|null $server_id
 * @property string|null $notes
 */
class GpuDevice extends Model
{
    protected $table = 'gpu_devices';

    /** @var list<string> */
    protected $fillable = ['provider_account_id', 'gpu_model_id', 'node', 'device_ref', 'status', 'server_id', 'notes'];
}

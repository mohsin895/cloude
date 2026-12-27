<?php

declare(strict_types=1);

namespace App\Modules\Gpu\Models;

use App\Core\Database\Model;
use App\Modules\Servers\Models\Server;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `gpu_allocations`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $server_id
 * @property string $gpu_model_id
 * @property int $count
 */
class GpuAllocation extends Model
{
    protected $table = 'gpu_allocations';

    /** @var list<string> */
    protected $fillable = ['server_id', 'gpu_model_id', 'count'];

    protected function casts(): array
    {
        return [
            'count' => 'integer',
        ];
    }

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class, 'server_id');
    }

    /** @return BelongsTo<GpuModel, $this> */
    public function gpuModel(): BelongsTo
    {
        return $this->belongsTo(GpuModel::class, 'gpu_model_id');
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Orders\Models;

use App\Core\Database\Concerns\AppendOnly;
use App\Core\Database\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Table `order_events` (append-only): the order timeline beside status changes — payment attempts,
 * verification, holds, notes and provisioning steps. Internal events are shown to staff only.
 *
 * @property string $id
 * @property string $order_id
 * @property string $type
 * @property string $message
 * @property array<string, mixed>|null $data
 * @property bool $internal
 * @property string|null $actor_type
 * @property string|null $actor_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class OrderEvent extends Model
{
    use AppendOnly;

    protected $table = 'order_events';

    /** @var list<string> */
    protected $fillable = ['order_id', 'type', 'message', 'data', 'internal', 'actor_type', 'actor_id'];

    protected function casts(): array
    {
        return ['data' => 'array', 'internal' => 'boolean'];
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    /** @return MorphTo<\Illuminate\Database\Eloquent\Model, $this> */
    public function actor(): MorphTo
    {
        return $this->morphTo();
    }
}

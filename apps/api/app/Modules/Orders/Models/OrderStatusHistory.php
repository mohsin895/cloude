<?php

declare(strict_types=1);

namespace App\Modules\Orders\Models;

use App\Core\Database\Concerns\AppendOnly;
use App\Core\Database\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Table `order_status_history`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $order_id
 * @property string|null $from_status
 * @property string $to_status
 * @property string|null $actor_type
 * @property string|null $actor_id
 * @property string|null $reason
 */
class OrderStatusHistory extends Model
{
    use AppendOnly;

    protected $table = 'order_status_history';

    /** @var list<string> */
    protected $fillable = ['order_id', 'from_status', 'to_status', 'actor_type', 'actor_id', 'reason'];

    protected function casts(): array
    {
        return [

        ];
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

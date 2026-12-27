<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Models;

use App\Core\Database\Concerns\AppendOnly;
use App\Core\Database\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `subscription_events`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $subscription_id
 * @property string $type
 * @property array<array-key, mixed>|null $payload
 */
class SubscriptionEvent extends Model
{
    use AppendOnly;

    protected $table = 'subscription_events';

    /** @var list<string> */
    protected $fillable = ['subscription_id', 'type', 'payload'];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
        ];
    }

    /** @return BelongsTo<Subscription, $this> */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class, 'subscription_id');
    }
}

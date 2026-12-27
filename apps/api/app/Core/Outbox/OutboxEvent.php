<?php

declare(strict_types=1);

namespace App\Core\Outbox;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Transactional outbox: domain events are inserted in the same DB transaction as the state change and
 * published to the queue afterwards by `php artisan outbox:relay`, so an event is never lost or sent
 * for a rolled-back change.
 *
 * @property string $id
 * @property string $type
 * @property string $aggregate_type
 * @property string $aggregate_id
 * @property int $attempts
 * @property string|null $last_error
 * @property array<string, mixed> $payload
 * @property CarbonImmutable|null $published_at
 */
class OutboxEvent extends Model
{
    protected $table = 'outbox_events';

    protected $fillable = ['type', 'aggregate_type', 'aggregate_id', 'payload', 'available_at', 'published_at', 'attempts', 'last_error'];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'available_at' => 'immutable_datetime',
            'published_at' => 'immutable_datetime',
            'attempts' => 'integer',
        ];
    }

    /** @param array<string, mixed> $payload */
    public static function record(string $type, \Illuminate\Database\Eloquent\Model $aggregate, array $payload): self
    {
        return self::query()->create([
            'type' => $type,
            'aggregate_type' => $aggregate->getMorphClass(),
            'aggregate_id' => (string) $aggregate->getKey(),
            'payload' => $payload,
            'available_at' => now(),
        ]);
    }
}

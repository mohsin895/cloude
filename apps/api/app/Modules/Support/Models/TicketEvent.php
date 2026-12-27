<?php

declare(strict_types=1);

namespace App\Modules\Support\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `ticket_events`.
 *
 * @property string $id
 * @property string $ticket_id
 * @property string|null $actor_type
 * @property string|null $actor_id
 * @property string $event
 * @property array<string, mixed>|null $data
 * @property bool $customer_visible
 * @property CarbonImmutable $created_at
 */
class TicketEvent extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'ticket_events';

    /** @var list<string> */
    protected $fillable = ['ticket_id', 'actor_type', 'actor_id', 'event', 'data', 'customer_visible'];

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'customer_visible' => 'boolean',
        ];
    }
}

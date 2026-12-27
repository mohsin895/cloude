<?php

declare(strict_types=1);

namespace App\Modules\Marketing\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `ad_conversions`: the outbox of server-side conversion events.
 *
 * @property string $id
 * @property string $destination
 * @property string $event_name
 * @property string $event_id
 * @property string|null $order_id
 * @property string $status
 * @property int $attempts
 * @property int|null $response_code
 * @property string|null $last_error
 * @property array<string, mixed> $consent
 * @property bool $sandbox
 * @property CarbonImmutable|null $sent_at
 */
class AdConversion extends Model
{
    protected $table = 'ad_conversions';

    /** @var list<string> */
    protected $fillable = ['destination', 'event_name', 'event_id', 'order_id', 'status', 'attempts', 'response_code', 'last_error', 'consent', 'sandbox', 'sent_at'];

    protected function casts(): array
    {
        return ['consent' => 'array', 'sandbox' => 'boolean', 'attempts' => 'integer', 'response_code' => 'integer', 'sent_at' => 'immutable_datetime'];
    }
}

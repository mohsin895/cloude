<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `notification_deliveries`.
 *
 * @property string $id
 * @property string|null $notifiable_type
 * @property string|null $notifiable_id
 * @property string|null $organization_id
 * @property string $topic
 * @property string $channel
 * @property string $status
 * @property string|null $reason
 * @property string|null $dedupe_key
 * @property string|null $provider
 * @property string|null $provider_ref
 * @property string|null $error
 * @property string|null $title
 * @property int $attempts
 * @property CarbonImmutable|null $sent_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class NotificationDelivery extends Model
{
    protected $table = 'notification_deliveries';

    /** @var list<string> */
    protected $fillable = ['notifiable_type', 'notifiable_id', 'organization_id', 'topic', 'channel', 'status', 'reason', 'dedupe_key', 'provider', 'provider_ref', 'error', 'title', 'attempts', 'sent_at'];

    protected function casts(): array
    {
        return [
            'sent_at' => 'immutable_datetime',
            'attempts' => 'integer',
        ];
    }
}

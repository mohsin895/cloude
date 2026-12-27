<?php

declare(strict_types=1);

namespace App\Modules\Notifications\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `notification_preferences`.
 *
 * @property string $id
 * @property string $notifiable_type
 * @property string $notifiable_id
 * @property string $topic_group
 * @property string $channel
 * @property bool $enabled
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class NotificationPreference extends Model
{
    protected $table = 'notification_preferences';

    /** @var list<string> */
    protected $fillable = ['notifiable_type', 'notifiable_id', 'topic_group', 'channel', 'enabled'];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
        ];
    }
}

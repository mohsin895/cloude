<?php

declare(strict_types=1);

namespace App\Modules\Administration\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `notification_templates`.
 *
 * @property string $id
 * @property string $key
 * @property string $channel
 * @property string $locale
 * @property string|null $subject
 * @property string $body
 * @property bool $active
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string|null $provider_template
 * @property string $approval_status
 */
class NotificationTemplate extends Model
{
    use Auditable;

    protected $table = 'notification_templates';

    /** @var list<string> */
    protected $fillable = ['key', 'channel', 'locale', 'subject', 'body', 'active', 'provider_template', 'approval_status'];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
        ];
    }
}

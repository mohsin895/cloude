<?php

declare(strict_types=1);

namespace App\Modules\Support\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `chat_transfers`.
 *
 * @property string $id
 * @property string $conversation_id
 * @property string|null $from_staff_id
 * @property string|null $to_staff_id
 * @property string|null $to_department_id
 * @property string|null $reason
 * @property CarbonImmutable $created_at
 */
class ChatTransfer extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'chat_transfers';

    /** @var list<string> */
    protected $fillable = ['conversation_id', 'from_staff_id', 'to_staff_id', 'to_department_id', 'reason'];
}

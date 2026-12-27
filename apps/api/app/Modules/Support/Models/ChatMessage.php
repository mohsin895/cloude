<?php

declare(strict_types=1);

namespace App\Modules\Support\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;

/**
 * Table `chat_messages`.
 *
 * @property string $id
 * @property string $conversation_id
 * @property string $sender
 * @property string|null $staff_user_id
 * @property string $body
 * @property CarbonImmutable $created_at
 * @property int $seq
 */
class ChatMessage extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'chat_messages';

    /** @var list<string> */
    protected $fillable = ['conversation_id', 'sender', 'staff_user_id', 'body'];

    protected function casts(): array
    {
        return [
            'seq' => 'integer',
        ];
    }
}

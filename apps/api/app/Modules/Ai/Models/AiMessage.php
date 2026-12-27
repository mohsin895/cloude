<?php

declare(strict_types=1);

namespace App\Modules\Ai\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Table `ai_messages`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $ai_conversation_id
 * @property string $role
 * @property string $content
 * @property int|null $tokens_in
 * @property int|null $tokens_out
 */
class AiMessage extends Model
{
    protected $table = 'ai_messages';

    /** @var list<string> */
    protected $fillable = ['ai_conversation_id', 'role', 'content', 'tokens_in', 'tokens_out'];

    protected function casts(): array
    {
        return [
            'tokens_in' => 'integer',
            'tokens_out' => 'integer',
        ];
    }

    /** @return BelongsTo<AiConversation, $this> */
    public function aiConversation(): BelongsTo
    {
        return $this->belongsTo(AiConversation::class, 'ai_conversation_id');
    }

    /** @return HasMany<AiToolCall, $this> */
    public function toolCalls(): HasMany
    {
        return $this->hasMany(AiToolCall::class, 'ai_message_id');
    }

    /** @return HasMany<AiFeedback, $this> */
    public function feedback(): HasMany
    {
        return $this->hasMany(AiFeedback::class, 'ai_message_id');
    }
}

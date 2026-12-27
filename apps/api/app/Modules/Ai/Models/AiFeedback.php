<?php

declare(strict_types=1);

namespace App\Modules\Ai\Models;

use App\Core\Database\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `ai_feedback`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $ai_message_id
 * @property int $rating
 * @property string|null $comment
 */
class AiFeedback extends Model
{
    protected $table = 'ai_feedback';

    /** @var list<string> */
    protected $fillable = ['ai_message_id', 'rating', 'comment'];

    protected function casts(): array
    {
        return [
            'rating' => 'integer',
        ];
    }

    /** @return BelongsTo<AiMessage, $this> */
    public function aiMessage(): BelongsTo
    {
        return $this->belongsTo(AiMessage::class, 'ai_message_id');
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Ai\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Table `ai_tool_calls`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $ai_message_id
 * @property string $tool
 * @property array<array-key, mixed> $arguments
 * @property array<array-key, mixed>|null $result
 * @property string $status
 * @property bool $requires_confirmation
 * @property string|null $confirmed_by_type
 * @property string|null $confirmed_by_id
 * @property CarbonImmutable|null $confirmed_at
 * @property CarbonImmutable|null $executed_at
 */
class AiToolCall extends Model
{
    use Auditable;

    protected $table = 'ai_tool_calls';

    /** @var list<string> */
    protected $fillable = ['ai_message_id', 'tool', 'arguments', 'result', 'status', 'requires_confirmation', 'confirmed_by_type', 'confirmed_by_id', 'confirmed_at', 'executed_at'];

    protected function casts(): array
    {
        return [
            'arguments' => 'array',
            'result' => 'array',
            'requires_confirmation' => 'boolean',
            'confirmed_at' => 'immutable_datetime',
            'executed_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<AiMessage, $this> */
    public function aiMessage(): BelongsTo
    {
        return $this->belongsTo(AiMessage::class, 'ai_message_id');
    }

    /** @return MorphTo<\Illuminate\Database\Eloquent\Model, $this> */
    public function confirmedBy(): MorphTo
    {
        return $this->morphTo();
    }
}

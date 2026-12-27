<?php

declare(strict_types=1);

namespace App\Modules\Ai\Models;

use App\Core\Database\Model;
use App\Modules\Companies\Models\Organization;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Identity\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Table `ai_conversations`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string|null $organization_id
 * @property string|null $user_id
 * @property string|null $staff_user_id
 * @property string $channel
 * @property string $status
 * @property string $model
 * @property string|null $title
 */
class AiConversation extends Model
{
    protected $table = 'ai_conversations';

    /** @var list<string> */
    protected $fillable = ['organization_id', 'user_id', 'staff_user_id', 'channel', 'status', 'model', 'title'];

    protected function casts(): array
    {
        return [

        ];
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<StaffUser, $this> */
    public function staffUser(): BelongsTo
    {
        return $this->belongsTo(StaffUser::class, 'staff_user_id');
    }

    /** @return HasMany<AiMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(AiMessage::class, 'ai_conversation_id');
    }
}

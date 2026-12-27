<?php

declare(strict_types=1);

namespace App\Modules\Marketing\Models;

use App\Core\Database\Concerns\AppendOnly;
use App\Core\Database\Model;
use App\Modules\Companies\Models\Organization;
use App\Modules\Identity\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `attribution_touches`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string|null $organization_id
 * @property string|null $user_id
 * @property string|null $campaign_id
 * @property string|null $utm_source
 * @property string|null $utm_medium
 * @property string|null $utm_campaign
 * @property string|null $utm_term
 * @property string|null $utm_content
 * @property string|null $landing_path
 * @property string|null $referrer
 * @property CarbonImmutable $occurred_at
 */
class AttributionTouch extends Model
{
    use AppendOnly;

    protected $table = 'attribution_touches';

    /** @var list<string> */
    protected $fillable = ['organization_id', 'user_id', 'campaign_id', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'landing_path', 'referrer', 'occurred_at'];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'immutable_datetime',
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

    /** @return BelongsTo<Campaign, $this> */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class, 'campaign_id');
    }
}

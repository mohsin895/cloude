<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Models;

use App\Core\Database\Model;
use App\Core\Website\RevalidatesWebsite;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Providers\Models\Location;
use App\Modules\Providers\Models\ProviderAccount;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Table `plan_provider_mappings`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $plan_id
 * @property string $provider_account_id
 * @property string|null $location_id
 * @property string $upstream_ref
 * @property int $priority
 * @property bool $active
 */
class PlanProviderMapping extends Model
{
    use RevalidatesWebsite;

    protected $table = 'plan_provider_mappings';

    /** @var list<string> */
    protected $fillable = ['plan_id', 'provider_account_id', 'location_id', 'upstream_ref', 'priority', 'active'];

    protected function casts(): array
    {
        return [
            'priority' => 'integer',
            'active' => 'boolean',
        ];
    }

    /** @return BelongsTo<Plan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'plan_id');
    }

    /** @return BelongsTo<ProviderAccount, $this> */
    public function providerAccount(): BelongsTo
    {
        return $this->belongsTo(ProviderAccount::class, 'provider_account_id');
    }

    /** @return BelongsTo<Location, $this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'location_id');
    }

    /** @return list<string> */
    public function websiteCacheTags(): array
    {
        return ['locations', 'catalog'];
    }
}

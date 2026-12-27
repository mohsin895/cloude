<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Models\Product;
use App\Modules\Companies\Models\Organization;
use App\Modules\Providers\Models\Location;
use App\Modules\Providers\Models\ProviderAccount;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Table `services`.
 *
 * @property string $id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $organization_id
 * @property string $product_id
 * @property string $plan_id
 * @property string|null $provider_account_id
 * @property string|null $location_id
 * @property string $status
 * @property string|null $suspension_reason
 * @property string|null $provider_ref
 * @property string|null $mail_account_id
 * @property string|null $label
 * @property CarbonImmutable|null $activated_at
 * @property CarbonImmutable|null $suspended_at
 * @property CarbonImmutable|null $terminated_at
 * @property CarbonImmutable|null $cancel_requested_at
 */
class Service extends Model
{
    use Auditable;

    protected $table = 'services';

    /** @var list<string> */
    protected $fillable = ['organization_id', 'product_id', 'plan_id', 'provider_account_id', 'location_id', 'status', 'suspension_reason', 'provider_ref', 'label', 'activated_at', 'suspended_at', 'terminated_at', 'cancel_requested_at', 'mail_account_id'];

    protected function casts(): array
    {
        return [
            'activated_at' => 'immutable_datetime',
            'suspended_at' => 'immutable_datetime',
            'terminated_at' => 'immutable_datetime',
            'cancel_requested_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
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

    /** @return HasMany<ProvisioningJob, $this> */
    public function provisioningJobs(): HasMany
    {
        return $this->hasMany(ProvisioningJob::class, 'service_id');
    }
}

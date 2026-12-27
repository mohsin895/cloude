<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Models;

use App\Core\Audit\Auditable;
use App\Core\Database\Model;
use App\Core\Reference\Currency;
use App\Core\Support\Money\MoneyCast;
use App\Modules\Companies\Models\Organization;
use App\Modules\Pricing\Models\PlanPrice;
use App\Modules\Provisioning\Models\Service;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Table `subscriptions`.
 *
 * @property string $id
 * @property string $billing_model
 * @property CarbonImmutable|null $past_due_at
 * @property CarbonImmutable|null $suspended_at
 * @property CarbonImmutable|null $grace_until
 * @property CarbonImmutable|null $renewal_invoiced_for
 * @property string|null $plan_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property string $service_id
 * @property string $organization_id
 * @property string $plan_price_id
 * @property string $cycle
 * @property string $currency
 * @property Money $amount
 * @property string $status
 * @property CarbonImmutable $current_period_start
 * @property CarbonImmutable $current_period_end
 * @property CarbonImmutable $next_due_at
 * @property bool $auto_renew
 * @property CarbonImmutable|null $cancel_at
 * @property CarbonImmutable|null $cancelled_at
 */
class Subscription extends Model
{
    use Auditable;

    protected $table = 'subscriptions';

    /** @var list<string> */
    protected $fillable = ['service_id', 'organization_id', 'plan_price_id', 'cycle', 'currency', 'amount', 'status', 'current_period_start', 'current_period_end', 'next_due_at', 'auto_renew', 'cancel_at', 'cancelled_at',
        'billing_model', 'past_due_at', 'suspended_at', 'grace_until', 'renewal_invoiced_for', 'plan_id'];

    protected function casts(): array
    {
        return [
            'amount' => MoneyCast::class.':currency',
            'current_period_start' => 'immutable_datetime',
            'current_period_end' => 'immutable_datetime',
            'next_due_at' => 'immutable_datetime',
            'auto_renew' => 'boolean',
            'cancel_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'past_due_at' => 'immutable_datetime',
            'suspended_at' => 'immutable_datetime',
            'grace_until' => 'immutable_datetime',
            'renewal_invoiced_for' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Service, $this> */
    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class, 'service_id');
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    /** @return BelongsTo<PlanPrice, $this> */
    public function planPrice(): BelongsTo
    {
        return $this->belongsTo(PlanPrice::class, 'plan_price_id');
    }

    /** @return BelongsTo<Currency, $this> */
    public function currencyModel(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'currency', 'code');
    }

    /** @return HasMany<SubscriptionEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(SubscriptionEvent::class, 'subscription_id');
    }
}

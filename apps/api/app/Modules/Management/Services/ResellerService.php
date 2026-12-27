<?php

declare(strict_types=1);

namespace App\Modules\Management\Services;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\ApiException;
use App\Core\Support\Money\MoneyMath;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Management\Models\ResellerAccount;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Reseller tiers. A reseller is an organisation with a discount percentage. Applying the discount writes ordinary contract
 * prices (organization_price_overrides) for the reseller organisation, one per current plan price: the price book, checkout
 * and invoices already honour those, so nothing about pricing is special-cased. Re-applying replaces earlier reseller prices
 * (identified by their note); contract prices set by hand for the same plan are left alone.
 */
final class ResellerService
{
    public const NOTE = 'Reseller tier discount';

    public function __construct(private readonly AuditLogger $audit) {}

    /** @return array{created: int, updated: int, skipped: int} */
    public function applyDiscount(ResellerAccount $r, StaffUser $staff): array
    {
        if ($r->status !== 'active') {
            throw ApiException::make('reseller.inactive', 'Only an active reseller can have its discount applied.', 409);
        }
        $pct = BigDecimal::of((string) $r->discount_percent);
        $created = $updated = $skipped = 0;
        $prices = DB::table('plan_prices')->where('effective_from', '<=', now())->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', now()))->whereNull('pricing_region_id')->get();
        // Retire this reseller's earlier tier prices (by note), then write the current ones.
        DB::table('organization_price_overrides')->where('organization_id', $r->organization_id)->where('note', self::NOTE)->delete();
        foreach ($prices as $p) {
            $manual = DB::table('organization_price_overrides')->where(['organization_id' => $r->organization_id, 'plan_id' => $p->plan_id, 'cycle' => $p->cycle, 'currency' => $p->currency])->exists();
            if ($manual) {
                $skipped++;

                continue;
            }
            if ($pct->isZero()) {
                continue;
            }
            $digits = MoneyMath::minorDigits($p->currency);
            $amount = BigDecimal::of((string) $p->amount)->multipliedBy(BigDecimal::of(100)->minus($pct))->dividedBy(100, $digits, RoundingMode::HalfUp);
            DB::table('organization_price_overrides')->insert(['id' => strtolower((string) Str::ulid()), 'organization_id' => $r->organization_id, 'plan_id' => $p->plan_id, 'cycle' => $p->cycle,
                'currency' => $p->currency, 'amount' => (string) $amount, 'setup_fee' => $p->setup_fee, 'starts_at' => now(), 'ends_at' => null, 'note' => self::NOTE, 'created_by' => $staff->id,
                'created_at' => now(), 'updated_at' => now()]);
            $created++;
        }
        $r->forceFill(['discount_applied_at' => now()])->save();
        $this->audit->record('reseller.discount_applied', $r, null, ['discount_percent' => (string) $r->discount_percent, 'created' => $created, 'skipped' => $skipped], [], $staff);

        return ['created' => $created, 'updated' => $updated, 'skipped' => $skipped];
    }
}

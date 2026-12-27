<?php

declare(strict_types=1);

namespace App\Modules\Management\Services;

use App\Core\Audit\AuditLogger;
use App\Core\Exceptions\ApiException;
use App\Core\Support\Money\MoneyMath;
use App\Modules\Affiliates\Models\AffiliatePayout;
use App\Modules\Affiliates\Models\Commission;
use App\Modules\Identity\Models\StaffUser;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Affiliate commissions. Accrual is a batch that is safe to repeat: for every referred organisation's order that has been paid
 * (within 12 months of the referral) and has no commission yet, one commission is recorded at the affiliate's rate on the
 * order's net amount (total less tax). Only active affiliates accrue. Staff approve or reverse commissions, bundle approved ones
 * into a payout, and mark the payout paid after they have actually transferred the money outside this system — no money moves
 * from here.
 */
final class AffiliateCommissions
{
    public const WINDOW_MONTHS = 12;

    public function __construct(private readonly AuditLogger $audit) {}

    public function accrue(): int
    {
        $created = 0;
        $rows = DB::table('referrals as r')->join('affiliates as a', fn ($j) => $j->on('a.id', '=', 'r.affiliate_id')->where('a.status', 'active'))
            ->join('orders as o', 'o.organization_id', '=', 'r.referred_organization_id')
            ->whereIn('o.status', ['paid', 'processing', 'provisioning', 'active'])->whereNotNull('o.paid_at')
            ->whereRaw("o.paid_at <= r.created_at + interval '".self::WINDOW_MONTHS." months'")->where('o.total', '>', 0)
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('commissions as c')->whereColumn('c.order_id', 'o.id')->whereColumn('c.affiliate_id', 'a.id'))
            ->get(['r.id as referral_id', 'a.id as affiliate_id', 'a.commission_rate_percent', 'o.id as order_id', 'o.currency', 'o.total', 'o.tax_total']);
        foreach ($rows as $r) {
            $net = BigDecimal::of((string) $r->total)->minus((string) $r->tax_total);
            $amount = $net->multipliedBy((string) $r->commission_rate_percent)->dividedBy(100, MoneyMath::minorDigits($r->currency), RoundingMode::HalfUp);
            if ($amount->isNegativeOrZero()) {
                continue;
            }
            try {
                DB::transaction(fn () => Commission::query()->create(['affiliate_id' => $r->affiliate_id, 'referral_id' => $r->referral_id, 'order_id' => $r->order_id, 'currency' => $r->currency, 'amount' => (string) $amount, 'status' => 'pending']));
                $created++;
            } catch (UniqueConstraintViolationException) {
                // Another run recorded it first.
            }
        }

        return $created;
    }

    public function decide(Commission $c, string $to, StaffUser $staff): Commission
    {
        $allowed = ['approved' => ['pending'], 'reversed' => ['pending', 'approved']];
        if (! in_array($c->status, $allowed[$to] ?? [], true)) {
            throw ApiException::make('commission.state', "A {$c->status} commission cannot be moved to {$to}.", 409);
        }
        $c->forceFill(['status' => $to, 'approved_at' => $to === 'approved' ? now() : $c->approved_at])->save();
        $this->audit->record('commission.'.$to, $c, null, null, [], $staff);

        return $c;
    }

    /** Bundle every approved, unpaid commission of this affiliate in one currency into a payout. */
    public function createPayout(string $affiliateId, string $currency, StaffUser $staff): AffiliatePayout
    {
        return DB::transaction(function () use ($affiliateId, $currency, $staff) {
            $c = Commission::query()->where(['affiliate_id' => $affiliateId, 'currency' => $currency, 'status' => 'approved'])->whereNull('affiliate_payout_id')->lockForUpdate()->get();
            if ($c->isEmpty()) {
                throw ApiException::make('payout.nothing', 'This affiliate has no approved commissions in that currency waiting for payout.', 409);
            }
            $total = $c->reduce(fn (BigDecimal $t, Commission $x) => $t->plus($x->amount->getAmount()), BigDecimal::zero());
            $p = AffiliatePayout::query()->create(['affiliate_id' => $affiliateId, 'currency' => $currency, 'amount' => (string) $total->toScale(MoneyMath::minorDigits($currency), RoundingMode::HalfUp), 'status' => 'approved']);
            Commission::query()->whereIn('id', $c->pluck('id'))->update(['affiliate_payout_id' => $p->id]);
            $this->audit->record('payout.created', $p, null, ['commissions' => $c->count(), 'amount' => (string) $total], [], $staff);

            return $p;
        });
    }

    public function markPaid(AffiliatePayout $p, string $reference, StaffUser $staff): AffiliatePayout
    {
        return DB::transaction(function () use ($p, $reference, $staff) {
            $p = AffiliatePayout::query()->whereKey($p->id)->lockForUpdate()->firstOrFail();
            if ($p->status !== 'approved') {
                throw ApiException::make('payout.state', 'Only an approved payout can be marked paid.', 409);
            }
            $p->forceFill(['status' => 'paid', 'reference' => $reference, 'paid_at' => now()])->save();
            Commission::query()->where('affiliate_payout_id', $p->id)->update(['status' => 'paid']);
            $this->audit->record('payout.paid', $p, null, ['reference' => $reference], [], $staff);

            return $p;
        });
    }

    public function reject(AffiliatePayout $p, StaffUser $staff): AffiliatePayout
    {
        return DB::transaction(function () use ($p, $staff) {
            $p = AffiliatePayout::query()->whereKey($p->id)->lockForUpdate()->firstOrFail();
            if ($p->status !== 'approved') {
                throw ApiException::make('payout.state', 'Only an approved payout can be rejected.', 409);
            }
            $p->forceFill(['status' => 'rejected'])->save();
            Commission::query()->where('affiliate_payout_id', $p->id)->update(['affiliate_payout_id' => null]);   // back to approved, payable again
            $this->audit->record('payout.rejected', $p, null, null, [], $staff);

            return $p;
        });
    }
}

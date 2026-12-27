<?php

declare(strict_types=1);

namespace App\Modules\Management\Http\Controllers\Admin;

use App\Core\Http\ApiResponse;
use App\Modules\Affiliates\Models\AffiliatePayout;
use App\Modules\Affiliates\Models\Commission;
use App\Modules\Identity\Models\StaffUser;
use App\Modules\Management\Services\AffiliateCommissions;
use App\Modules\Portal\Services\ListQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Affiliate finance: commissions, payouts and the accrual run (the affiliate records themselves are in the generic resource screen). */
final class AffiliateController
{
    public function __construct(private readonly AffiliateCommissions $service) {}

    public function overview(): JsonResponse
    {
        return ApiResponse::ok([
            'commissions' => DB::table('commissions')->groupBy('status', 'currency')->selectRaw('status, currency, count(*) as n, sum(amount)::text as amount')->orderBy('status')->get(),
            'payouts' => DB::table('affiliate_payouts')->groupBy('status', 'currency')->selectRaw('status, currency, count(*) as n, sum(amount)::text as amount')->orderBy('status')->get(),
            'affiliates' => DB::table('affiliates')->groupBy('status')->selectRaw('status, count(*) as n')->pluck('n', 'status'),
            'referrals' => DB::table('referrals')->count(), 'window_months' => AffiliateCommissions::WINDOW_MONTHS,
        ]);
    }

    public function commissions(Request $request): JsonResponse
    {
        $q = DB::table('commissions as c')->join('affiliates as a', 'a.id', '=', 'c.affiliate_id')->leftJoin('orders as o', 'o.id', '=', 'c.order_id')
            ->when($request->query('status'), fn ($w, $s) => $w->whereIn('c.status', explode(',', (string) $s)))
            ->when($request->query('affiliate'), fn ($w, $s) => $w->where('c.affiliate_id', $s))
            ->select('c.id', 'c.status', 'c.currency', 'c.amount', 'c.created_at', 'c.approved_at', 'c.affiliate_payout_id', 'a.code as affiliate', 'a.id as affiliate_id', 'o.number as order_number');
        ListQuery::sort($q, $request, ['created_at' => 'c.created_at', 'amount' => 'c.amount', 'status' => 'c.status'], '-created_at');
        $page = $q->paginate(ListQuery::perPage($request));

        return ApiResponse::ok($page->items(), ['pagination' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()]]);
    }

    public function decide(Request $request, string $commission): JsonResponse
    {
        $d = $request->validate(['to' => ['required', Rule::in(['approved', 'reversed'])]]);
        /** @var StaffUser $staff */
        $staff = $request->user();
        $c = $this->service->decide(Commission::query()->findOrFail($commission), $d['to'], $staff);

        return ApiResponse::ok(['id' => $c->id, 'status' => $c->status]);
    }

    public function accrue(): JsonResponse
    {
        return ApiResponse::ok(['recorded' => $this->service->accrue()]);
    }

    public function payouts(Request $request): JsonResponse
    {
        $q = DB::table('affiliate_payouts as p')->join('affiliates as a', 'a.id', '=', 'p.affiliate_id')
            ->when($request->query('status'), fn ($w, $s) => $w->whereIn('p.status', explode(',', (string) $s)))
            ->select('p.id', 'p.status', 'p.currency', 'p.amount', 'p.reference', 'p.paid_at', 'p.created_at', 'a.code as affiliate', 'a.id as affiliate_id')->orderByDesc('p.created_at');
        $page = $q->paginate(ListQuery::perPage($request));

        return ApiResponse::ok($page->items(), ['pagination' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()]]);
    }

    public function createPayout(Request $request): JsonResponse
    {
        $d = $request->validate(['affiliate_id' => ['required', 'string', 'size:26', 'exists:affiliates,id'], 'currency' => ['required', Rule::in((array) config('nelsis.money.enabled_currencies'))]]);
        /** @var StaffUser $staff */
        $staff = $request->user();
        $p = $this->service->createPayout($d['affiliate_id'], $d['currency'], $staff);

        return ApiResponse::created(['id' => $p->id, 'amount' => (string) $p->amount->getAmount(), 'currency' => $p->currency]);
    }

    public function payoutAction(Request $request, string $payout, string $action): JsonResponse
    {
        /** @var StaffUser $staff */
        $staff = $request->user();
        $p = AffiliatePayout::query()->findOrFail($payout);
        $p = match ($action) {
            'paid' => $this->service->markPaid($p, (string) $request->validate(['reference' => ['required', 'string', 'min:3', 'max:120']])['reference'], $staff),
            default => $this->service->reject($p, $staff),
        };

        return ApiResponse::ok(['id' => $p->id, 'status' => $p->status]);
    }
}

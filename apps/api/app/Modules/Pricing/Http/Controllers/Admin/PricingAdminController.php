<?php

declare(strict_types=1);

namespace App\Modules\Pricing\Http\Controllers\Admin;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\Catalog\Http\Controllers\Admin\CatalogAdminController;
use App\Modules\Pricing\Models\BillingCycle;
use App\Modules\Pricing\Models\Coupon;
use App\Modules\Pricing\Models\OrganizationPriceOverride;
use App\Modules\Pricing\Models\PricingRegion;
use App\Modules\Pricing\Models\TaxRate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Staff management of billing cycles, pricing regions, tax rules, promotions and organisation
 * contract prices. Requires pricing.manage (reads: catalog.view).
 */
final class PricingAdminController
{
    // ── Billing cycles ────────────────────────────────────────────────────────

    public function cycles(): JsonResponse
    {
        return ApiResponse::ok(BillingCycle::query()->orderBy('sort')->get()->map(fn (BillingCycle $c) => $c->toArray() + [
            'plan_prices' => DB::table('plan_prices')->where('cycle', $c->code)->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', now()))->count(),
        ]));
    }

    public function saveCycle(Request $request, string $cycle): JsonResponse
    {
        $model = BillingCycle::query()->findOrFail($cycle);
        $data = $request->validate(['label' => ['required', 'string', 'max:60'], 'active' => ['required', 'boolean'], 'sort' => ['required', 'integer', 'min:0', 'max:100']]);
        if (! $data['active'] && BillingCycle::query()->where('active', true)->where('code', '!=', $model->code)->doesntExist()) {
            throw ApiException::make('pricing.last_cycle', 'At least one billing period must stay active.', 409);
        }
        $model->update($data);

        return ApiResponse::ok($model);
    }

    // ── Pricing regions ───────────────────────────────────────────────────────

    public function regions(): JsonResponse
    {
        return ApiResponse::ok(PricingRegion::query()->orderBy('sort')->get()->map(fn (PricingRegion $r) => $r->toArray() + [
            'plan_prices' => DB::table('plan_prices')->where('pricing_region_id', $r->id)->count(),
        ]));
    }

    public function saveRegion(Request $request, ?string $region = null): JsonResponse
    {
        $model = $region ? PricingRegion::query()->findOrFail($region) : new PricingRegion;
        $data = $request->validate([
            'code' => ['required', 'string', 'max:40', CatalogAdminController::SLUG, Rule::unique('pricing_regions', 'code')->ignore($model->id)],
            'name' => ['required', 'string', 'max:120'],
            'country_codes' => ['required', 'array', 'min:1', 'max:250'],
            'country_codes.*' => ['string', 'size:2', 'distinct', 'exists:countries,code'],
            'default_currency' => ['required', Rule::in((array) config('nelsis.money.enabled_currencies'))],
            'active' => ['required', 'boolean'],
            'sort' => ['nullable', 'integer', 'min:0'],
        ]);
        $data['country_codes'] = array_map('strtoupper', $data['country_codes']);
        // A country may belong to one active region only, so a buyer's region is never ambiguous.
        foreach (PricingRegion::query()->where('active', true)->where('id', '!=', $model->id ?? '')->get() as $other) {
            $clash = array_intersect($other->country_codes, $data['country_codes']);
            if ($data['active'] && $clash) {
                throw ApiException::make('pricing.region_overlap', implode(', ', $clash).' already belong to '.$other->name.'.', 409);
            }
        }
        $model->fill(array_merge($data, ['sort' => $data['sort'] ?? ($model->sort ?? 0)]))->save();

        return $region ? ApiResponse::ok($model) : ApiResponse::created($model);
    }

    public function deleteRegion(string $region): JsonResponse
    {
        $model = PricingRegion::query()->findOrFail($region);
        if (DB::table('plan_prices')->where('pricing_region_id', $model->id)->exists()) {
            throw ApiException::make('pricing.region_in_use', 'Prices are set for this region. Deactivate it instead.', 409);
        }
        $model->delete();

        return ApiResponse::noContent();
    }

    // ── Tax rules ─────────────────────────────────────────────────────────────

    public function taxRules(): JsonResponse
    {
        return ApiResponse::ok(TaxRate::query()->orderBy('country_code')->orderBy('region')->orderByDesc('priority')->get());
    }

    public function saveTaxRule(Request $request, ?string $rule = null): JsonResponse
    {
        $model = $rule ? TaxRate::query()->findOrFail($rule) : new TaxRate;
        $data = $request->validate([
            'country_code' => ['required', 'string', 'size:2', 'exists:countries,code'],
            'region' => ['nullable', 'string', 'max:60'],
            'name' => ['required', 'string', 'max:80'],
            'rate_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            'inclusive' => ['required', 'boolean'],
            'tax_class' => ['nullable', 'string', 'max:40', 'regex:/^[a-z0-9_-]+$/'],
            'priority' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'effective_from' => ['required', 'date'],
            'effective_to' => ['nullable', 'date', 'after:effective_from'],
            'active' => ['required', 'boolean'],
        ]);
        $data['country_code'] = strtoupper($data['country_code']);
        $model->fill(array_merge($data, ['priority' => $data['priority'] ?? 0, 'rate_percent' => (string) $data['rate_percent']]))->save();

        return $rule ? ApiResponse::ok($model) : ApiResponse::created($model);
    }

    public function deleteTaxRule(string $rule): JsonResponse
    {
        TaxRate::query()->findOrFail($rule)->delete();

        return ApiResponse::noContent();
    }

    // ── Promotions ────────────────────────────────────────────────────────────

    public function promotions(Request $request): JsonResponse
    {
        $state = $request->validate(['state' => ['nullable', Rule::in(['running', 'scheduled', 'ended', 'inactive'])]])['state'] ?? null;
        $rows = Coupon::query()->withCount('redemptions')
            ->when($state === 'running', fn ($q) => $q->where('active', true)->where(fn ($w) => $w->whereNull('starts_at')->orWhere('starts_at', '<=', now()))->where(fn ($w) => $w->whereNull('ends_at')->orWhere('ends_at', '>', now())))
            ->when($state === 'scheduled', fn ($q) => $q->where('active', true)->where('starts_at', '>', now()))
            ->when($state === 'ended', fn ($q) => $q->where('ends_at', '<=', now()))
            ->when($state === 'inactive', fn ($q) => $q->where('active', false))
            ->orderByDesc('active')->orderByDesc('priority')->orderByDesc('created_at')->get();

        return ApiResponse::ok($rows);
    }

    public function savePromotion(Request $request, ?string $promotion = null): JsonResponse
    {
        $model = $promotion ? Coupon::query()->findOrFail($promotion) : new Coupon;
        $data = $request->validate([
            'kind' => ['required', Rule::in(['code', 'automatic'])],
            'code' => ['nullable', 'required_if:kind,code', 'prohibited_if:kind,automatic', 'string', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/', Rule::unique('coupons', 'code')->ignore($model->id)],
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:300'],
            'type' => ['required', Rule::in(['percent', 'fixed'])],
            'value' => ['required', 'numeric', 'gt:0', Rule::when($request->input('type') === 'percent', ['max:100'])],
            'currency' => ['nullable', 'required_if:type,fixed', 'prohibited_if:type,percent', Rule::in((array) config('nelsis.money.enabled_currencies'))],
            'applies_to' => ['nullable', 'array'],
            'applies_to.products' => ['nullable', 'array'],
            'applies_to.products.*' => ['string', 'exists:products,id'],
            'applies_to.plans' => ['nullable', 'array'],
            'applies_to.plans.*' => ['string', 'exists:plans,id'],
            'applies_to.cycles' => ['nullable', 'array'],
            'applies_to.cycles.*' => ['string', 'exists:billing_cycles,code'],
            'applies_to.addons' => ['nullable', 'boolean'],
            'applies_to_setup' => ['required', 'boolean'],
            'first_cycle_only' => ['required', 'boolean'],
            'recurring_cycles' => ['nullable', 'integer', 'min:1', 'max:120', 'prohibited_if:first_cycle_only,true'],
            'min_term_months' => ['nullable', 'integer', 'min:1', 'max:120'],
            'countries' => ['nullable', 'array'],
            'countries.*' => ['string', 'size:2', 'exists:countries,code'],
            'max_redemptions' => ['nullable', 'integer', 'min:1'],
            'per_customer_limit' => ['nullable', 'integer', 'min:1'],
            'new_customers_only' => ['required', 'boolean'],
            'stackable' => ['required', 'boolean'],
            'priority' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after:starts_at'],
            'active' => ['required', 'boolean'],
        ]);
        if ($data['kind'] === 'automatic') {
            $data['code'] = null;
        }
        if ($data['type'] === 'percent') {
            $data['currency'] = null;
        }
        $data['countries'] = isset($data['countries']) && $data['countries'] ? array_map('strtoupper', $data['countries']) : null;
        $data['applies_to'] = array_filter($data['applies_to'] ?? [], fn ($v) => $v !== null && $v !== [] && $v !== false) ?: null;
        $data['value'] = (string) $data['value'];
        $model->fill(array_merge($data, ['priority' => $data['priority'] ?? 0]))->save();

        return $promotion ? ApiResponse::ok($model) : ApiResponse::created($model);
    }

    public function deletePromotion(string $promotion): JsonResponse
    {
        $model = Coupon::query()->findOrFail($promotion);
        if (DB::table('coupon_redemptions')->where('coupon_id', $model->id)->exists() || DB::table('orders')->where('coupon_id', $model->id)->exists()) {
            throw ApiException::make('pricing.promotion_used', 'This promotion has been used, so it stays on record. Deactivate it instead.', 409);
        }
        $model->delete();

        return ApiResponse::noContent();
    }

    // ── Organisation contract prices (enterprise pricing) ─────────────────────

    public function overrides(Request $request): JsonResponse
    {
        $org = $request->validate(['organization_id' => ['nullable', 'string', 'size:26']])['organization_id'] ?? null;

        return ApiResponse::ok(DB::table('organization_price_overrides as o')->join('organizations as g', 'g.id', '=', 'o.organization_id')
            ->join('plans as pl', 'pl.id', '=', 'o.plan_id')->join('products as p', 'p.id', '=', 'pl.product_id')
            ->when($org, fn ($q) => $q->where('o.organization_id', $org))->orderByDesc('o.created_at')
            ->get(['o.*', 'g.name as organization', 'pl.name as plan', 'p.name as product']));
    }

    public function saveOverride(Request $request, ?string $override = null): JsonResponse
    {
        $model = $override ? OrganizationPriceOverride::query()->findOrFail($override) : new OrganizationPriceOverride;
        $data = $request->validate([
            'organization_id' => [$model->exists ? 'prohibited' : 'required', 'string', 'exists:organizations,id'],
            'plan_id' => [$model->exists ? 'prohibited' : 'required', 'string', 'exists:plans,id'],
            'cycle' => [$model->exists ? 'prohibited' : 'required', 'string', 'exists:billing_cycles,code'],
            'currency' => [$model->exists ? 'prohibited' : 'required', Rule::in((array) config('nelsis.money.enabled_currencies'))],
            'amount' => ['required', 'string', CatalogAdminController::MONEY],
            'setup_fee' => ['nullable', 'string', CatalogAdminController::MONEY],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['nullable', 'date', 'after:starts_at'],
            'note' => ['nullable', 'string', 'max:300'],
        ]);
        $scope = $model->exists ? $model->only(['organization_id', 'plan_id', 'cycle', 'currency']) : array_intersect_key($data, array_flip(['organization_id', 'plan_id', 'cycle', 'currency']));
        $overlap = OrganizationPriceOverride::query()->where($scope)->where('id', '!=', $model->id ?? '')
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $data['starts_at']))
            ->when($data['ends_at'] ?? null, fn ($q, $end) => $q->where('starts_at', '<', $end))->exists();
        if ($overlap) {
            throw ApiException::make('pricing.override_overlap', 'Another contract price for this plan, period and currency overlaps these dates.', 409);
        }
        $model->fill(array_merge($data, ['setup_fee' => $data['setup_fee'] ?? '0', 'created_by' => $model->created_by ?? $request->user()?->getKey()]))->save();

        return $override ? ApiResponse::ok($model) : ApiResponse::created($model);
    }

    public function deleteOverride(string $override): JsonResponse
    {
        OrganizationPriceOverride::query()->findOrFail($override)->delete();

        return ApiResponse::noContent();
    }
}

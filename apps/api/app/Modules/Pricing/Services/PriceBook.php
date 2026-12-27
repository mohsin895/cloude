<?php

declare(strict_types=1);

namespace App\Modules\Pricing\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Reads prices from the database. Nothing is converted or estimated: a plan that has no price row
 * for a cycle and currency is simply not sold in that combination.
 *
 *  - Plan prices: the row effective now; a row for the buyer's pricing region beats the global row;
 *    when windows overlap (a promotional price inside a base price), the latest-starting row wins.
 *  - Option and add-on prices are global.
 *  - An organisation's contract price (organization_price_overrides) replaces the plan price.
 */
final class PriceBook
{
    /** @var array<string, int>|null */
    private ?array $months = null;

    /** cycle code → months (0 for hourly), active cycles only. @return array<string, int> */
    public function cycles(): array
    {
        return $this->months ??= DB::table('billing_cycles')->where('active', true)->orderBy('sort')->pluck('months', 'code')->map(fn ($m) => (int) $m)->all();
    }

    /** Rows with code, label and months. @return Collection<int, \stdClass> */
    public function cycleRows(): Collection
    {
        return DB::table('billing_cycles')->where('active', true)->orderBy('sort')->get(['code', 'label', 'months']);
    }

    /** The active pricing region that lists this country, if any. */
    public function regionForCountry(?string $country): ?\stdClass
    {
        if (! $country) {
            return null;
        }

        return DB::table('pricing_regions')->where('active', true)->whereRaw('country_codes @> ?::jsonb', [json_encode([strtoupper($country)])])->orderBy('sort')->first();
    }

    /**
     * Current plan prices, best row per (plan, cycle, currency).
     *
     * @param  list<string>  $planIds
     * @return array<string, array<string, \stdClass>> plan id → "cycle|currency" → row
     */
    public function planPrices(array $planIds, ?string $regionId = null, ?CarbonImmutable $at = null): array
    {
        if ($planIds === []) {
            return [];
        }
        $at ??= CarbonImmutable::now();
        $cycles = array_keys($this->cycles());
        $rows = DB::table('plan_prices')->whereIn('plan_id', $planIds)->whereIn('cycle', $cycles)
            ->whereIn('currency', (array) config('nelsis.money.enabled_currencies'))
            ->where('effective_from', '<=', $at)->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', $at))
            ->where(fn ($q) => $q->whereNull('pricing_region_id')->when($regionId, fn ($w) => $w->orWhere('pricing_region_id', $regionId)))
            // regional rows first, then the latest window; if a promotion and a regular price start at the same instant, the promotion
            // (the row that records a regular_amount) wins, so the result never depends on row order
            ->orderByRaw('pricing_region_id IS NULL')->orderByDesc('effective_from')->orderByRaw('regular_amount IS NULL')
            ->get();
        $out = [];
        foreach ($rows as $r) {
            $out[$r->plan_id][$r->cycle.'|'.$r->currency] ??= $r;
        }

        return $out;
    }

    public function planPrice(string $planId, string $cycle, string $currency, ?string $regionId = null): ?\stdClass
    {
        return $this->planPrices([$planId], $regionId)[$planId][$cycle.'|'.$currency] ?? null;
    }

    /** A contract price for this organisation, plan, cycle and currency in effect now. */
    public function override(?string $organizationId, string $planId, string $cycle, string $currency): ?\stdClass
    {
        if (! $organizationId) {
            return null;
        }

        return DB::table('organization_price_overrides')->where(['organization_id' => $organizationId, 'plan_id' => $planId, 'cycle' => $cycle, 'currency' => $currency])
            ->where('starts_at', '<=', now())->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->orderByDesc('starts_at')->first();
    }

    /**
     * Option value prices. Values with no price rows at all are included at no charge; values that have
     * rows but none for this cycle and currency are not offered in that combination.
     *
     * @param  list<string>  $valueIds
     * @return array<string, array{priced:bool, rows: array<string, \stdClass>}>
     */
    public function optionPrices(array $valueIds): array
    {
        $out = array_fill_keys($valueIds, ['priced' => false, 'rows' => []]);
        foreach (DB::table('option_prices')->whereIn('configurable_option_value_id', $valueIds)->get() as $r) {
            $out[$r->configurable_option_value_id]['priced'] = true;
            $out[$r->configurable_option_value_id]['rows'][$r->cycle.'|'.$r->currency] = $r;
        }

        return $out;
    }

    /**
     * Add-on prices: recurring add-ons by "cycle|currency", one-time add-ons by "|currency".
     *
     * @param  list<string>  $addonIds
     * @return array<string, array<string, \stdClass>>
     */
    public function addonPrices(array $addonIds): array
    {
        $out = [];
        foreach (DB::table('addon_prices')->whereIn('addon_id', $addonIds)->get() as $r) {
            $out[$r->addon_id][($r->cycle ?? '').'|'.$r->currency] = $r;
        }

        return $out;
    }

    /** Monthly equivalent in minor units, or null for hourly. */
    public function monthlyEquivalent(int $minor, string $cycle): ?int
    {
        $months = $this->cycles()[$cycle] ?? 0;

        return $months > 0 ? intdiv($minor + intdiv($months, 2), $months) : null;
    }
}

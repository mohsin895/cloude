<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Services;

use App\Core\Support\Money\MoneyMath;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Models\Product;
use App\Modules\Pricing\Models\PlanPrice;
use App\Modules\Provisioning\Models\PlanProviderMapping;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Builds the public catalog payloads (Category, Plan, PlanPrice in docs/api/public-api.openapi.yaml)
 * from active products, plans and the prices in effect right now. Money leaves as integer minor units.
 */
final class CatalogPresenter
{
    private const MONTHS = ['monthly' => 1, 'quarterly' => 3, 'semiannual' => 6, 'annual' => 12, 'biennial' => 24, 'triennial' => 36];

    /** @return Collection<int, Product> */
    public function activeProducts(?string $slug = null): Collection
    {
        return Product::query()
            ->where('status', 'active')
            ->where('kind', '!=', 'domain') // domains are sold through the TLD price list, not as a category
            // listings show public products; a direct link also opens an unlisted one
            ->when($slug, fn ($q) => $q->where('slug', $slug)->where('visibility', '!=', 'hidden'), fn ($q) => $q->where('visibility', 'public'))
            ->with(['plans' => fn ($q) => $q->where('status', 'active')->where('visibility', 'public')->orderBy('sort')->orderBy('name')])
            ->orderBy('sort')->orderBy('name')
            ->get();
    }

    /** @param Collection<int, Plan> $plans @return array<string, Collection<int, PlanPrice>> */
    public function currentPrices(Collection $plans): array
    {
        $now = now();

        return PlanPrice::query()
            ->whereIn('plan_id', $plans->pluck('id'))
            ->whereNull('pricing_region_id') // the website shows global prices; regional prices appear in quotes
            ->whereIn('cycle', DB::table('billing_cycles')->where('active', true)->pluck('code'))
            ->where('effective_from', '<=', $now)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', $now))
            ->whereIn('currency', config('nelsis.money.enabled_currencies'))
            ->orderByDesc('effective_from')
            ->get()
            ->unique(fn (PlanPrice $p) => $p->plan_id.'|'.$p->cycle.'|'.$p->currency) // latest effective row wins
            ->groupBy('plan_id')
            ->all();
    }

    /** @param Collection<int, Plan> $plans @return array<string, list<string>> */
    public function planLocations(Collection $plans): array
    {
        // Staff-managed plan locations win; plans without any fall back to provider mappings.
        $managed = DB::table('plan_locations as pl')->join('locations as l', 'l.id', '=', 'pl.location_id')
            ->whereIn('pl.plan_id', $plans->pluck('id'))->where('pl.status', '!=', 'hidden')->whereIn('l.status', ['live', 'coming_soon'])
            ->orderBy('pl.sort')->orderBy('l.sort')->get(['pl.plan_id', 'l.code'])
            ->groupBy('plan_id')->map(fn ($rows) => $rows->pluck('code')->values()->all())->all();

        return $managed + PlanProviderMapping::query()
            ->whereIn('plan_id', $plans->pluck('id'))
            ->where('active', true)
            ->whereNotNull('location_id')
            ->join('locations', 'locations.id', '=', 'plan_provider_mappings.location_id')
            ->whereIn('locations.status', ['live', 'coming_soon'])
            ->orderBy('locations.sort')
            ->get(['plan_provider_mappings.plan_id', 'locations.code'])
            ->groupBy('plan_id')
            ->map(fn ($rows) => $rows->pluck('code')->unique()->values()->all())
            ->all();
    }

    /** @param Collection<int, PlanPrice> $prices @return array<string, mixed> */
    public function plan(Plan $plan, Product $product, Collection $prices, array $locations): array
    {
        $order = array_flip(array_keys(self::MONTHS + ['hourly' => 0]));

        return [
            'id' => $plan->id,
            'slug' => $plan->slug,
            'name' => $plan->name,
            'tagline' => $plan->tagline,
            'category_slug' => $product->slug,
            'featured' => $plan->featured,
            'specs' => $this->specs($plan),
            'features' => array_values($plan->features ?? []),
            'prices' => $plan->availability === 'quote' ? [] : $prices
                ->sortBy(fn (PlanPrice $p) => [$order[$p->cycle] ?? 99, $p->currency])
                ->map(fn (PlanPrice $p) => [
                    'cycle' => $p->cycle,
                    'currency' => $p->currency,
                    'amount_minor' => MoneyMath::toMinor($p->amount),
                    'setup_fee_minor' => MoneyMath::toMinor($p->setup_fee),
                    'regular_amount_minor' => $p->regular_amount ? MoneyMath::toMinor($p->regular_amount) : null,
                ])->values()->all(),
            'locations' => $locations,
            'availability' => $plan->availability,
            'order_url' => rtrim((string) config('nelsis.portal_url'), '/').'/order/'.$product->slug.'/'.$plan->slug,
        ];
    }

    /** Highlighted attribute values when the plan has any, otherwise the legacy free-form specs. @return list<array<string, mixed>> */
    private function specs(Plan $plan): array
    {
        if (! array_key_exists($plan->id, $this->attributeCache ?? [])) {
            $this->attributeCache = (app(Attributes::class)->forPlans([$plan->id]) + [$plan->id => []]) + ($this->attributeCache ?? []);
        }
        $attrs = array_values(array_filter($this->attributeCache[$plan->id] ?? [], fn ($a) => $a['highlight']));
        if ($attrs === []) {
            return array_values($plan->specs ?? []);
        }

        return array_map(function ($a) {
            // Plain numbers travel as value + unit; worded values ("Unmetered", "12 cores / 24 threads") as written.
            $plain = $a['number'] !== null && $a['value'] === Attributes::number($a['number']).($a['unit'] ? ' '.$a['unit'] : '');

            return ['key' => $a['key'], 'label' => $a['label'], 'value' => $plain ? Attributes::number($a['number']) : $a['value'], 'unit' => $plain ? $a['unit'] : null];
        }, $attrs);
    }

    /** @var array<string, list<array<string, mixed>>>|null */
    private ?array $attributeCache = null;

    /** Preload attribute values for many plans (one query). @param Collection<int, Plan> $plans */
    public function preloadAttributes(Collection $plans): void
    {
        $ids = $plans->pluck('id')->all();
        $this->attributeCache = app(Attributes::class)->forPlans($ids) + array_fill_keys($ids, []);
    }

    /**
     * Lowest price per currency: the monthly price when one exists; otherwise the cycle with the lowest
     * monthly equivalent, reported with its real cycle and amount (never an implied monthly figure).
     *
     * @param  list<array<string, mixed>>  $plans  presented plans
     * @return list<array{amount_minor:int, currency:string, cycle:string}>
     */
    public function startingPrices(array $plans): array
    {
        $best = [];
        foreach ($plans as $plan) {
            foreach ($plan['prices'] as $price) {
                if ($price['amount_minor'] <= 0 || $price['cycle'] === 'hourly') {
                    continue;
                }
                $monthly = $price['cycle'] === 'monthly';
                $score = [$monthly ? 0 : 1, $price['amount_minor'] / self::MONTHS[$price['cycle']]];
                $cur = $price['currency'];
                if (! isset($best[$cur]) || $score < $best[$cur]['score']) {
                    $best[$cur] = ['score' => $score, 'value' => ['amount_minor' => $price['amount_minor'], 'currency' => $cur, 'cycle' => $price['cycle']]];
                }
            }
        }
        $out = array_column($best, 'value');
        usort($out, fn ($a, $b) => array_search($a['currency'], config('nelsis.money.enabled_currencies'), true) <=> array_search($b['currency'], config('nelsis.money.enabled_currencies'), true));

        return $out;
    }

    /** @return list<array{category: array<string, mixed>, plans: list<array<string, mixed>>}> */
    public function categories(?string $slug = null): array
    {
        $products = $this->activeProducts($slug);
        $plans = $products->flatMap->plans;
        $prices = $this->currentPrices($plans);
        $locations = $this->planLocations($plans);
        $this->preloadAttributes($plans);

        return $products->map(function (Product $product) use ($prices, $locations) {
            $plans = $product->plans->map(fn (Plan $plan) => $this->plan($plan, $product, $prices[$plan->id] ?? collect(), $locations[$plan->id] ?? []))->values()->all();

            return [
                'category' => [
                    'slug' => $product->slug,
                    'name' => $product->name,
                    'kind' => $product->kind,
                    'summary' => $product->summary,
                    'plan_count' => count($plans),
                    'starting_prices' => $this->startingPrices($plans),
                ],
                'plans' => $plans,
            ];
        })->values()->all();
    }
}

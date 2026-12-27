<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Services;

use App\Modules\Pricing\Services\Minor;
use App\Modules\Pricing\Services\PriceBook;
use App\Modules\Provisioning\Services\Availability;
use Illuminate\Support\Facades\DB;

/**
 * Plan search, comparison and recommendation over public catalog data. Every figure comes from
 * plan attributes and current prices; nothing is estimated.
 */
final class CatalogSearch
{
    /**
     * Need → attribute key for each attribute set, used by recommendation. A plan must meet every need
     * the customer gives ("at least"); unlimited meets any amount.
     */
    public const NEEDS = [
        'hosting' => ['websites' => 'websites', 'storage_gb' => 'storage', 'databases' => 'databases', 'email_accounts' => 'email_accounts', 'ram_gb' => 'ram', 'cpu' => 'cpu'],
        'server' => ['vcpu' => 'vcpu', 'ram_gb' => 'ram', 'storage_gb' => 'storage', 'bandwidth_tb' => 'bandwidth', 'ipv4' => 'ipv4'],
        'gpu' => ['gpu_count' => 'gpu_count', 'vram_gb' => 'vram', 'vcpu' => 'vcpu', 'ram_gb' => 'ram', 'storage_gb' => 'storage'],
        'email' => ['mailboxes' => 'mailboxes', 'storage_gb' => 'storage_per_mailbox', 'domains' => 'domains'],
    ];

    public function __construct(
        private readonly Attributes $attributes,
        private readonly PriceBook $prices,
        private readonly Availability $availability,
    ) {}

    /**
     * Public, orderable-looking plans with product, attributes, monthly-equivalent price and locations.
     *
     * @param  array{set?:?string, product?:?string, q?:?string, location?:?string, currency?:string, plan_ids?:list<string>, include_unlisted?:bool}  $f
     * @return list<array<string, mixed>>
     */
    public function plans(array $f): array
    {
        $cur = $f['currency'] ?? (string) config('nelsis.money.default_currency');
        $q = DB::table('plans as pl')->join('products as p', 'p.id', '=', 'pl.product_id')
            ->where('pl.status', 'active')->where('p.status', 'active')->where('p.kind', '!=', 'domain')
            ->when($f['include_unlisted'] ?? false, fn ($w) => $w->where('pl.visibility', '!=', 'hidden')->where('p.visibility', '!=', 'hidden'),
                fn ($w) => $w->where('pl.visibility', 'public')->where('p.visibility', 'public'))
            ->when($f['set'] ?? null, fn ($w, $s) => $w->where('p.attribute_set', $s))
            ->when($f['product'] ?? null, fn ($w, $s) => $w->where('p.slug', $s))
            ->when($f['plan_ids'] ?? null, fn ($w, $ids) => $w->whereIn('pl.id', $ids))
            ->orderBy('p.sort')->orderBy('pl.sort');
        $terms = array_values(array_filter(preg_split('/\s+/', mb_strtolower(trim((string) ($f['q'] ?? '')))) ?: []));
        $rows = $q->get(['pl.id', 'pl.slug', 'pl.name', 'pl.tagline', 'pl.description', 'pl.featured', 'pl.availability', 'p.id as product_id', 'p.slug as product_slug',
            'p.name as product_name', 'p.summary as product_summary', 'p.search_keywords', 'p.attribute_set', 'p.quote_only']);
        $ids = $rows->pluck('id')->all();
        $attrs = $this->attributes->forPlans($ids);
        $prices = $this->prices->planPrices($ids);
        $locations = $this->availability->forPlans($ids);

        $out = [];
        foreach ($rows as $r) {
            $a = $attrs[$r->id] ?? [];
            $score = 0;
            if ($terms) {
                $haystack = [
                    3 => mb_strtolower("{$r->name} {$r->product_name}"),
                    2 => mb_strtolower("{$r->search_keywords} ".implode(' ', array_column($a, 'value'))),
                    1 => mb_strtolower("{$r->tagline} {$r->description} {$r->product_summary}"),
                ];
                foreach ($terms as $t) {
                    $hit = 0;
                    foreach ($haystack as $w => $text) {
                        if (str_contains($text, $t)) {
                            $hit = max($hit, $w);
                        }
                    }
                    if ($hit === 0) {
                        continue 2; // every term must match somewhere
                    }
                    $score += $hit;
                }
            }
            $locs = array_map(fn ($l) => array_diff_key($l, ['location_id' => true]), $locations[$r->id] ?? []);
            if (($f['location'] ?? null) && ! collect($locs)->contains(fn ($l) => $l['code'] === $f['location'] && in_array($l['status'], ['available', 'limited'], true))) {
                continue;
            }
            $monthly = $this->monthly($prices[$r->id] ?? [], $cur);
            $out[] = [
                'id' => $r->id, 'slug' => $r->slug, 'name' => $r->name, 'tagline' => $r->tagline, 'featured' => (bool) $r->featured,
                'availability' => $r->quote_only ? 'quote' : $r->availability,
                'product' => ['id' => $r->product_id, 'slug' => $r->product_slug, 'name' => $r->product_name, 'attribute_set' => $r->attribute_set],
                'attributes' => $a, 'locations' => $locs,
                'price' => $r->quote_only || $r->availability === 'quote' ? null : $monthly,
                'score' => $score,
            ];
        }

        return $out;
    }

    /**
     * Cheapest current price in a currency, as its real cycle and amount plus the monthly equivalent.
     *
     * @param  array<string, \stdClass>  $rows  "cycle|currency" → price row
     * @return array{cycle:string, currency:string, amount_minor:int, monthly_equivalent_minor:int}|null
     */
    public function monthly(array $rows, string $cur): ?array
    {
        $best = null;
        foreach ($rows as $r) {
            if ($r->currency !== $cur || ($this->prices->cycles()[$r->cycle] ?? 0) === 0) {
                continue;
            }
            $amount = Minor::of($r->amount, $cur);
            $eq = (int) $this->prices->monthlyEquivalent($amount, $r->cycle);
            $prefer = $r->cycle === 'monthly' ? 0 : 1;
            if ($best === null || [$prefer, $eq] < [$best['prefer'], $best['monthly_equivalent_minor']]) {
                $best = ['prefer' => $prefer, 'cycle' => $r->cycle, 'currency' => $cur, 'amount_minor' => $amount, 'monthly_equivalent_minor' => $eq];
            }
        }
        unset($best['prefer']);

        return $best ?: null;
    }

    /**
     * @param  array<string, array{min?:float|int|string|null, max?:float|int|string|null}>  $filters  attribute key → range
     * @return list<array<string, mixed>>
     */
    public function search(string $q, ?string $set, array $filters, ?int $maxMonthlyMinor, string $currency, ?string $location, string $sort): array
    {
        $plans = $this->plans(['q' => $q, 'set' => $set, 'location' => $location, 'currency' => $currency]);
        $plans = array_values(array_filter($plans, function ($p) use ($filters, $maxMonthlyMinor) {
            foreach ($filters as $key => $range) {
                $v = Attributes::amount($p['attributes'], $key);
                if ($v === null) {
                    return false;
                }
                if (isset($range['min']) && $range['min'] !== '' && $v < (float) $range['min']) {
                    return false;
                }
                if (isset($range['max']) && $range['max'] !== '' && $v > (float) $range['max']) {
                    return false;
                }
            }

            return $maxMonthlyMinor === null || ($p['price'] && $p['price']['monthly_equivalent_minor'] <= $maxMonthlyMinor);
        }));
        usort($plans, match ($sort) {
            'price' => fn ($a, $b) => [$a['price'] === null, $a['price']['monthly_equivalent_minor'] ?? 0] <=> [$b['price'] === null, $b['price']['monthly_equivalent_minor'] ?? 0],
            'price_desc' => fn ($a, $b) => [$a['price'] === null, -($a['price']['monthly_equivalent_minor'] ?? 0)] <=> [$b['price'] === null, -($b['price']['monthly_equivalent_minor'] ?? 0)],
            default => fn ($a, $b) => [-$a['score'], ! $a['featured']] <=> [-$b['score'], ! $b['featured']],
        });

        return $plans;
    }

    /**
     * Rows aligned for 2–4 plans: every comparable attribute any of them has, plus price and locations.
     *
     * @param  list<string>  $planIds
     * @return array{plans: list<array<string, mixed>>, rows: list<array{key:string, label:string, values: list<string|null>, best:int|null}>}
     */
    public function compare(array $planIds, string $currency): array
    {
        $plans = $this->plans(['plan_ids' => $planIds, 'currency' => $currency, 'include_unlisted' => true]);
        $byId = array_column($plans, null, 'id');
        $plans = array_values(array_filter(array_map(fn ($id) => $byId[$id] ?? null, $planIds)));
        $keys = [];
        foreach ($plans as $p) {
            foreach ($p['attributes'] as $a) {
                if ($a['comparable']) {
                    $keys[$a['key']] ??= ['label' => $a['label'], 'numeric' => in_array($a['data_type'], ['integer', 'decimal'], true)];
                }
            }
        }
        $rows = [];
        foreach ($keys as $key => $meta) {
            $values = [];
            $nums = [];
            foreach ($plans as $i => $p) {
                $found = collect($p['attributes'])->firstWhere('key', $key);
                $values[] = $found['value'] ?? null;
                $nums[$i] = $meta['numeric'] ? Attributes::amount($p['attributes'], $key) : null;
            }
            $present = array_filter($nums, fn ($n) => $n !== null);
            $best = $meta['numeric'] && count($present) > 1 && count(array_unique(array_map('strval', $present))) > 1 ? array_search(max($present), $present, true) : null;
            $rows[] = ['key' => $key, 'label' => $meta['label'], 'values' => $values, 'best' => $best === false ? null : $best];
        }
        $rows[] = ['key' => 'locations', 'label' => 'Locations', 'values' => array_map(fn ($p) => $p['locations'] ? implode(', ', array_map(fn ($l) => $l['city'], $p['locations'])) : null, $plans), 'best' => null];

        return ['plans' => $plans, 'rows' => $rows];
    }

    /**
     * Rule-based recommendation: plans in the set that meet every stated need, cheapest first (a
     * featured plan wins a tie); the next larger plan is offered as headroom. When nothing meets the
     * needs, the closest plans are returned with the gaps and a pointer to a custom quote.
     *
     * @param  array<string, float|int>  $needs
     * @return array<string, mixed>
     */
    public function recommend(string $set, array $needs, string $currency, ?int $budgetMonthlyMinor, ?string $location): array
    {
        $map = self::NEEDS[$set] ?? [];
        $needs = array_filter(array_intersect_key($needs, $map), fn ($v) => is_numeric($v) && $v > 0);
        $plans = array_values(array_filter($this->plans(['set' => $set, 'currency' => $currency, 'location' => $location]), fn ($p) => $p['availability'] !== 'sold_out'));
        $scored = [];
        foreach ($plans as $p) {
            $gaps = [];
            $reasons = [];
            $fit = 0.0;
            foreach ($needs as $need => $amount) {
                $attr = collect($p['attributes'])->firstWhere('key', $map[$need]);
                $have = Attributes::amount($p['attributes'], $map[$need]);
                if ($have === null) {
                    $gaps[] = ['need' => $need, 'wanted' => $amount, 'has' => null, 'label' => $attr['label'] ?? $map[$need]];

                    continue;
                }
                if ($have < $amount) {
                    $gaps[] = ['need' => $need, 'wanted' => $amount, 'has' => $have, 'label' => $attr['label']];
                    $fit += $have / $amount;

                    continue;
                }
                $fit += 1;
                $reasons[] = sprintf('%s: %s covers your %s', $attr['label'], $attr['value'], Attributes::number((float) $amount).($attr['unit'] ? ' '.$attr['unit'] : ''));
            }
            $price = $p['price']['monthly_equivalent_minor'] ?? null;
            if ($budgetMonthlyMinor !== null && $price !== null && $price > $budgetMonthlyMinor) {
                $gaps[] = ['need' => 'budget', 'wanted' => $budgetMonthlyMinor, 'has' => $price, 'label' => 'Monthly budget'];
            }
            $scored[] = $p + ['reasons' => $reasons, 'gaps' => $gaps, 'fit' => $needs ? $fit / count($needs) : 1.0];
        }
        $matching = array_values(array_filter($scored, fn ($p) => $p['gaps'] === []));
        usort($matching, fn ($a, $b) => [$a['price'] === null, $a['price']['monthly_equivalent_minor'] ?? PHP_INT_MAX, ! $a['featured']] <=> [$b['price'] === null, $b['price']['monthly_equivalent_minor'] ?? PHP_INT_MAX, ! $b['featured']]);
        if ($matching) {
            return ['match' => 'exact', 'recommended' => $matching[0], 'alternatives' => array_slice($matching, 1, 2), 'needs' => $needs];
        }
        usort($scored, fn ($a, $b) => [-$a['fit'], count($a['gaps'])] <=> [-$b['fit'], count($b['gaps'])]);

        return ['match' => $scored ? 'closest' : 'none', 'recommended' => null, 'alternatives' => array_slice($scored, 0, 3), 'needs' => $needs,
            'message' => 'No standard plan meets every requirement. The closest plans are shown; request a custom quote for a configuration built to your needs.'];
    }
}

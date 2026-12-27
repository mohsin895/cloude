<?php

declare(strict_types=1);

namespace App\Modules\Pricing\Services;

use App\Modules\Provisioning\Services\Availability;
use Illuminate\Support\Facades\DB;

/**
 * The pricing engine. Given a plan, billing cycle, currency, location, option choices, add-ons, an
 * optional promotion code, the billing country and (for signed-in customers) the organisation, it
 * returns every line, discount and tax in minor units plus availability problems.
 *
 * All figures come from the database (plan, option and add-on prices, promotions, tax rules,
 * capacity pools). When something cannot be priced or ordered the quote is returned with
 * `orderable: false` and an issue explaining why, never with an invented figure.
 */
final class QuoteCalculator
{
    public const MAX_QUANTITY = 20;

    public function __construct(
        private readonly PriceBook $prices,
        private readonly PromotionEngine $promotions,
        private readonly TaxResolver $tax,
        private readonly Availability $availability,
    ) {}

    /**
     * @param  array{plan_id:string, cycle:string, currency:string, location?:?string, options?:array<string, mixed>, addons?:list<array{slug:string, quantity?:int}>,
     *               promo_code?:?string, country?:?string, region?:?string, quantity?:int, organization_id?:?string}  $in
     * @return array<string, mixed>
     */
    public function quote(array $in): array
    {
        $issues = [];
        $warnings = [];
        $cur = strtoupper($in['currency']);
        $cycle = $in['cycle'];
        $qty = max(1, min(self::MAX_QUANTITY, (int) ($in['quantity'] ?? 1)));
        $country = isset($in['country']) && $in['country'] ? strtoupper($in['country']) : null;
        $orgId = $in['organization_id'] ?? null;
        $cycles = $this->prices->cycles();

        $plan = DB::table('plans as pl')->join('products as p', 'p.id', '=', 'pl.product_id')->where('pl.id', $in['plan_id'])
            ->first(['pl.*', 'p.slug as product_slug', 'p.name as product_name', 'p.status as product_status', 'p.visibility as product_visibility',
                'p.requires_location', 'p.quote_only', 'p.tax_class', 'p.kind']);
        if (! $plan) {
            return $this->fail('plan.not_found', 'This plan does not exist.');
        }
        if ($plan->status !== 'active' || $plan->product_status !== 'active' || $plan->visibility === 'hidden' || $plan->product_visibility === 'hidden') {
            $issues[] = ['code' => 'plan.unavailable', 'message' => 'This plan is not currently sold.'];
        }
        if ($plan->quote_only || $plan->availability === 'quote') {
            $issues[] = ['code' => 'plan.quote_only', 'message' => 'This plan is priced individually. Request a quote and our team will reply with a price.'];
        }
        if ($plan->availability === 'sold_out') {
            $issues[] = ['code' => 'plan.sold_out', 'message' => 'This plan is sold out.'];
        }
        if (! in_array($cur, (array) config('nelsis.money.enabled_currencies'), true)) {
            return $this->fail('currency.unsupported', "Prices are not available in {$cur}.");
        }
        if (! array_key_exists($cycle, $cycles)) {
            return $this->fail('cycle.unsupported', 'This billing period is not offered.');
        }
        $region = $this->prices->regionForCountry($country);

        // Location and capacity.
        $location = null;
        $planLocations = DB::table('plan_locations as pl')->join('locations as l', 'l.id', '=', 'pl.location_id')->where('pl.plan_id', $plan->id)->where('pl.status', '!=', 'hidden')
            ->get(['l.id', 'l.code', 'l.city', 'l.country_code', 'l.status as location_status', 'pl.status']);
        if ($plan->requires_location || $planLocations->isNotEmpty()) {
            $code = $in['location'] ?? null;
            $location = $code ? $planLocations->firstWhere('code', $code) : null;
            if (! $code) {
                $issues[] = ['code' => 'location.required', 'message' => 'Choose a data-centre location.'];
            } elseif (! $location) {
                $issues[] = ['code' => 'location.unavailable', 'message' => 'This plan is not offered in that location.'];
            } elseif ($location->location_status !== 'live') {
                $issues[] = ['code' => 'location.coming_soon', 'message' => "{$location->city} is not open for orders yet."];
            } elseif ($location->status === 'sold_out') {
                $issues[] = ['code' => 'location.sold_out', 'message' => "This plan is sold out in {$location->city}."];
            } else {
                $reqs = DB::table('plan_resource_requirements')->where('plan_id', $plan->id)->get(['resource', 'units'])->all();
                $cap = $this->availability->capacity($reqs, $location->id, $qty);
                if ($cap['state'] === 'insufficient') {
                    $issues[] = ['code' => 'capacity.insufficient', 'message' => $cap['free_instances'] ? "Only {$cap['free_instances']} can be provisioned in {$location->city} right now." : "There is no free capacity for this plan in {$location->city} right now."];
                } elseif ($cap['state'] === 'unverified') {
                    $warnings[] = "Our team confirms capacity in {$location->city} before provisioning.";
                }
            }
        }

        // Plan price (contract price for the organisation first).
        $lines = [];
        $override = $this->prices->override($orgId, $plan->id, $cycle, $cur);
        $price = $override ? null : $this->prices->planPrice($plan->id, $cycle, $cur, $region?->id);
        if (! $override && ! $price) {
            $issues[] = ['code' => 'price.missing', 'message' => 'This plan has no price for the selected billing period and currency.'];
        } else {
            $row = $override ?? $price;
            $lines[] = [
                'kind' => 'plan', 'key' => $plan->slug, 'label' => "{$plan->product_name} — {$plan->name}", 'quantity' => $qty,
                'recurring_minor' => Minor::of($row->amount, $cur, $qty), 'setup_minor' => Minor::of($row->setup_fee, $cur, $qty),
                'regular_minor' => ! $override && $price->regular_amount ? Minor::of($price->regular_amount, $cur, $qty) : null,
                'note' => $override ? 'Contract price' : ($price->label ?? null), 'tax_class' => $plan->tax_class,
            ];
        }

        // Configurable options.
        [$optionLines, $optionIssues] = $this->options($plan, $in['options'] ?? [], $cycle, $cur, $qty);
        array_push($lines, ...$optionLines);
        array_push($issues, ...$optionIssues);

        // Add-ons.
        [$addonLines, $addonIssues] = $this->addons($plan->product_id, $in['addons'] ?? [], $cycle, $cur, $qty);
        array_push($lines, ...$addonLines);
        array_push($issues, ...$addonIssues);

        $sum = fn (string $kind, string $field) => array_sum(array_map(fn ($l) => $l[$field], array_filter($lines, fn ($l) => $kind === 'addon' ? $l['kind'] === 'addon' : $l['kind'] !== 'addon')));
        $promo = $this->promotions->apply([
            'currency' => $cur, 'cycle' => $cycle, 'months' => $cycles[$cycle], 'product_id' => $plan->product_id, 'plan_id' => $plan->id,
            'country' => $country, 'organization_id' => $orgId,
            'plan_recurring' => $override ? 0 : $sum('plan', 'recurring_minor'), 'plan_setup' => $override ? 0 : $sum('plan', 'setup_minor'),
            'addon_recurring' => $sum('addon', 'recurring_minor'), 'addon_setup' => $sum('addon', 'setup_minor'),
        ], $in['promo_code'] ?? null);
        if ($override && ($in['promo_code'] ?? null)) {
            $warnings[] = 'Promotions do not apply on top of a contract price.';
        }
        array_push($warnings, ...$promo['notes']);

        $recurring = array_sum(array_column($lines, 'recurring_minor'));
        $setup = array_sum(array_column($lines, 'setup_minor'));
        $discountFirst = array_sum(array_column($promo['applied'], 'amount_minor'));
        $discountRenewal = array_sum(array_column($promo['applied'], 'renewal_amount_minor'));
        $hourly = $cycles[$cycle] === 0;

        $firstNet = $hourly ? $setup : $recurring + $setup - $discountFirst;
        $renewalNet = $recurring - $discountRenewal;
        $tax = $this->taxes($lines, $country, $in['region'] ?? null, $cur, $firstNet, $renewalNet);
        if (! $country) {
            $warnings[] = 'Tax is calculated from your billing address at checkout.';
        } elseif (! $tax['lines']) {
            $warnings[] = 'No tax applies to this order for the selected country, according to our current tax rules.';
        }
        if ($hourly) {
            $warnings[] = 'Usage is billed per hour. The amount due today covers setup only.';
        }

        $orderable = $issues === [];

        return [
            'orderable' => $orderable,
            'issues' => array_merge($issues, $promo['issues']),
            'warnings' => array_values(array_unique($warnings)),
            'plan' => ['id' => $plan->id, 'slug' => $plan->slug, 'name' => $plan->name, 'product' => ['slug' => $plan->product_slug, 'name' => $plan->product_name]],
            'cycle' => $cycle, 'billing_unit' => $hourly ? 'hour' : 'cycle', 'months' => $cycles[$cycle],
            'currency' => $cur, 'quantity' => $qty, 'country' => $country,
            'pricing_region' => $region ? ['code' => $region->code, 'name' => $region->name] : null,
            'location' => $location ? ['code' => $location->code, 'city' => $location->city, 'country_code' => $location->country_code] : null,
            'contract_price' => (bool) $override,
            'lines' => array_map(fn ($l) => array_diff_key($l, ['tax_class' => true]), $lines),
            'discounts' => $promo['applied'],
            'taxes' => $tax['lines'],
            'totals' => [
                'recurring_minor' => $recurring, 'setup_minor' => $setup,
                'discount_minor' => $discountFirst,
                'tax_minor' => $tax['first'], 'tax_inclusive' => $tax['inclusive'],
                'due_today_minor' => $firstNet + ($tax['inclusive'] ? 0 : $tax['first']),
                'renewal_minor' => $renewalNet + ($tax['inclusive'] ? 0 : $tax['renewal']),
                'monthly_equivalent_minor' => $this->prices->monthlyEquivalent($renewalNet + ($tax['inclusive'] ? 0 : $tax['renewal']), $cycle),
            ],
        ];
    }

    /** @return array{0: list<array<string, mixed>>, 1: list<array{code:string, message:string}>} */
    private function options(object $plan, array $chosen, string $cycle, string $cur, int $qty): array
    {
        $lines = [];
        $issues = [];
        $options = DB::table('configurable_options')->where(['product_id' => $plan->product_id, 'active' => true])->orderBy('sort')->get();
        $options = $options->filter(fn ($o) => $o->plan_ids === null || in_array($plan->id, json_decode($o->plan_ids, true) ?: [], true));
        $known = $options->pluck('key')->all();
        foreach (array_keys($chosen) as $k) {
            if (! in_array($k, $known, true)) {
                $issues[] = ['code' => 'option.unknown', 'message' => "“{$k}” is not an option for this plan."];
            }
        }
        $values = DB::table('configurable_option_values')->whereIn('configurable_option_id', $options->pluck('id'))->where('active', true)->orderBy('sort')->get()->groupBy('configurable_option_id');
        $prices = $this->prices->optionPrices($values->flatten()->pluck('id')->all());

        foreach ($options as $o) {
            $vals = $values->get($o->id, collect());
            $raw = $chosen[$o->key] ?? null;
            $value = null;
            $units = 1;
            if ($o->type === 'select') {
                $value = $raw !== null ? $vals->firstWhere('value', (string) $raw) : $vals->firstWhere('is_default', true);
                if ($raw !== null && ! $value) {
                    $issues[] = ['code' => 'option.invalid', 'message' => "Choose a valid {$o->label}."];

                    continue;
                }
                if (! $value) {
                    if ($o->required) {
                        $issues[] = ['code' => 'option.required', 'message' => "Choose {$o->label}."];
                    }

                    continue;
                }
            } elseif ($o->type === 'boolean') {
                if (! filter_var($raw, FILTER_VALIDATE_BOOL)) {
                    continue;
                }
                $value = $vals->first();
            } else { // quantity
                $units = $raw === null ? (int) ($o->min_quantity ?? 0) : (int) $raw;
                if (($o->min_quantity !== null && $units < $o->min_quantity) || ($o->max_quantity !== null && $units > $o->max_quantity) || ($units - (int) ($o->min_quantity ?? 0)) % max(1, (int) $o->step) !== 0 || $units < 0) {
                    $issues[] = ['code' => 'option.invalid', 'message' => sprintf('%s must be between %d and %d%s.', $o->label, $o->min_quantity ?? 0, $o->max_quantity ?? 0, $o->step > 1 ? " in steps of {$o->step}" : '')];

                    continue;
                }
                if ($units === 0) {
                    continue;
                }
                $value = $vals->first();
            }
            if (! $value) {
                continue;
            }
            $p = $prices[$value->id] ?? ['priced' => false, 'rows' => []];
            $row = $p['rows'][$cycle.'|'.$cur] ?? null;
            if ($p['priced'] && ! $row) {
                $issues[] = ['code' => 'option.price_missing', 'message' => "{$o->label}: {$value->label} is not offered for this billing period and currency."];

                continue;
            }
            $lines[] = [
                'kind' => 'option', 'key' => $o->key, 'label' => $o->type === 'quantity' ? "{$o->label}: {$units}".($o->unit ? " {$o->unit}" : '') : "{$o->label}: {$value->label}",
                'quantity' => $qty * $units, 'value' => $o->type === 'quantity' ? $units : $value->value,
                'recurring_minor' => $row ? Minor::of($row->amount, $cur, $qty * $units) : 0,
                'setup_minor' => $row ? Minor::of($row->setup_fee, $cur, $qty * $units) : 0,
                'regular_minor' => null, 'note' => $row ? null : 'Included', 'tax_class' => $plan->tax_class,
            ];
        }

        return [$lines, $issues];
    }

    /** @return array{0: list<array<string, mixed>>, 1: list<array{code:string, message:string}>} */
    private function addons(string $productId, array $chosen, string $cycle, string $cur, int $qty): array
    {
        $lines = [];
        $issues = [];
        if ($chosen === []) {
            return [[], []];
        }
        $slugs = array_map(fn ($a) => (string) ($a['slug'] ?? ''), $chosen);
        $addons = DB::table('addons as a')->join('addon_product as ap', 'ap.addon_id', '=', 'a.id')->where('ap.product_id', $productId)
            ->whereIn('a.slug', $slugs)->where('a.status', 'active')->where('a.visibility', '!=', 'hidden')->get(['a.*'])->keyBy('slug');
        $prices = $this->prices->addonPrices($addons->pluck('id')->all());
        foreach ($chosen as $c) {
            $a = $addons->get((string) ($c['slug'] ?? ''));
            if (! $a) {
                $issues[] = ['code' => 'addon.invalid', 'message' => 'One of the selected add-ons is not available for this product.'];

                continue;
            }
            $n = max(1, (int) ($c['quantity'] ?? 1));
            if ($n > $a->max_quantity) {
                $issues[] = ['code' => 'addon.quantity', 'message' => "{$a->name} is limited to {$a->max_quantity}."];

                continue;
            }
            $row = $a->billing === 'one_time' ? ($prices[$a->id]['|'.$cur] ?? null) : ($prices[$a->id][$cycle.'|'.$cur] ?? null);
            if (! $row) {
                $issues[] = ['code' => 'addon.price_missing', 'message' => "{$a->name} is not offered for this billing period and currency."];

                continue;
            }
            $units = $n * $qty;
            $lines[] = [
                'kind' => 'addon', 'key' => $a->slug, 'label' => $a->name.($n > 1 ? " × {$n}" : ''), 'quantity' => $units,
                'recurring_minor' => $a->billing === 'one_time' ? 0 : Minor::of($row->amount, $cur, $units),
                'setup_minor' => Minor::of($row->setup_fee, $cur, $units) + ($a->billing === 'one_time' ? Minor::of($row->amount, $cur, $units) : 0),
                'regular_minor' => null, 'note' => $a->billing === 'one_time' ? 'One-time' : null, 'tax_class' => $a->tax_class,
            ];
        }

        return [$lines, $issues];
    }

    /**
     * Tax per tax class, applied to each class's share of the discounted amounts.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return array{lines: list<array<string, mixed>>, first:int, renewal:int, inclusive:bool}
     */
    private function taxes(array $lines, ?string $country, ?string $region, string $cur, int $firstNet, int $renewalNet): array
    {
        $byClass = [];
        foreach ($lines as $l) {
            $byClass[$l['tax_class']] = ($byClass[$l['tax_class']] ?? 0) + $l['recurring_minor'] + $l['setup_minor'];
        }
        $gross = array_sum($byClass) ?: 1;
        $out = [];
        $first = 0;
        $renewal = 0;
        $inclusive = false;
        foreach ($byClass as $class => $amount) {
            $rule = $this->tax->rule($country, $region, (string) $class);
            if (! $rule || (float) $rule->rate_percent <= 0) {
                continue;
            }
            $share = fn (int $total) => intdiv($total * $amount, $gross);
            $f = $rule->inclusive ? Minor::includedTax($share($firstNet), (string) $rule->rate_percent, $cur) : Minor::percent($share($firstNet), (string) $rule->rate_percent, $cur);
            $r = $rule->inclusive ? Minor::includedTax($share($renewalNet), (string) $rule->rate_percent, $cur) : Minor::percent($share($renewalNet), (string) $rule->rate_percent, $cur);
            $inclusive = $inclusive || (bool) $rule->inclusive;
            $first += $f;
            $renewal += $r;
            $out[] = ['name' => $rule->name, 'rate_percent' => rtrim(rtrim((string) $rule->rate_percent, '0'), '.'), 'inclusive' => (bool) $rule->inclusive, 'amount_minor' => $f, 'renewal_amount_minor' => $r];
        }

        return ['lines' => $out, 'first' => $first, 'renewal' => $renewal, 'inclusive' => $inclusive];
    }

    /** @return array<string, mixed> */
    private function fail(string $code, string $message): array
    {
        return ['orderable' => false, 'issues' => [['code' => $code, 'message' => $message]], 'warnings' => [], 'lines' => [], 'discounts' => [], 'taxes' => [], 'totals' => null];
    }
}

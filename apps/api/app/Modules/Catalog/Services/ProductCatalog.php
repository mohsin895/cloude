<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Services;

use App\Core\Support\Money\MoneyMath;
use App\Modules\Pricing\Services\PriceBook;
use App\Modules\Provisioning\Services\Availability;
use Illuminate\Support\Facades\DB;

/**
 * Everything needed to configure one product: plans with attributes, prices and per-location
 * availability; configurable options and add-ons with their prices; billing cycles; automatic
 * promotions running now; and the billing countries the price engine knows about.
 */
final class ProductCatalog
{
    public function __construct(
        private readonly Attributes $attributes,
        private readonly PriceBook $prices,
        private readonly Availability $availability,
    ) {}

    /** @return array<string, mixed>|null */
    public function detail(string $slug): ?array
    {
        $product = DB::table('products as p')->leftJoin('product_groups as g', 'g.id', '=', 'p.product_group_id')
            ->where('p.slug', $slug)->where('p.status', 'active')->where('p.visibility', '!=', 'hidden')->where('p.kind', '!=', 'domain')
            ->first(['p.*', 'g.slug as group_slug', 'g.name as group_name']);
        if (! $product) {
            return null;
        }
        $plans = DB::table('plans')->where(['product_id' => $product->id, 'status' => 'active'])->where('visibility', '!=', 'hidden')->orderBy('sort')->orderBy('name')->get();
        $ids = $plans->pluck('id')->all();
        $attrs = $this->attributes->forPlans($ids);
        $prices = $this->prices->planPrices($ids);
        $locations = $this->availability->forPlans($ids);
        $portal = rtrim((string) config('nelsis.portal_url'), '/');
        $cycleOrder = array_flip(array_keys($this->prices->cycles()));

        return [
            'product' => [
                'id' => $product->id, 'slug' => $product->slug, 'name' => $product->name, 'summary' => $product->summary, 'description' => $product->description,
                'kind' => $product->kind, 'attribute_set' => $product->attribute_set, 'requires_location' => (bool) $product->requires_location,
                'requires_domain' => (bool) $product->requires_domain, 'quote_only' => (bool) $product->quote_only,
                'group' => $product->group_slug ? ['slug' => $product->group_slug, 'name' => $product->group_name] : null,
            ],
            'attributes' => $this->attributes->definitions($product->attribute_set)->map(fn ($d): array => [
                'key' => $d->key, 'label' => $d->label, 'unit' => $d->unit, 'data_type' => $d->data_type, 'help' => $d->help, 'comparable' => (bool) $d->comparable, 'filterable' => (bool) $d->filterable,
            ])->values()->all(),
            'plans' => $plans->map(fn ($p): array => [
                'id' => $p->id, 'slug' => $p->slug, 'name' => $p->name, 'tagline' => $p->tagline, 'description' => $p->description,
                'featured' => (bool) $p->featured, 'availability' => $p->availability, 'listed' => $p->visibility === 'public',
                'attributes' => $attrs[$p->id] ?? [],
                'features' => json_decode((string) $p->features, true) ?: [],
                'prices' => $p->availability === 'quote' || $product->quote_only ? [] : collect($prices[$p->id] ?? [])
                    ->sortBy(fn ($r): array => [$cycleOrder[$r->cycle] ?? 99, $r->currency])
                    ->map(fn ($r): array => [
                        'cycle' => $r->cycle, 'currency' => $r->currency, 'amount_minor' => self::minor($r->amount, $r->currency),
                        'setup_fee_minor' => self::minor($r->setup_fee, $r->currency),
                        'regular_amount_minor' => $r->regular_amount ? self::minor($r->regular_amount, $r->currency) : null,
                        'label' => $r->label, 'ends_at' => $r->effective_to,
                    ])->values()->all(),
                'locations' => array_map(fn ($l) => array_diff_key($l, ['location_id' => true]), $locations[$p->id] ?? []),
                'order_url' => $portal.'/order/'.$product->slug.'/'.$p->slug,
            ])->values()->all(),
            'options' => $this->options($product->id),
            'addons' => $this->addons($product->id),
            'cycles' => $this->prices->cycleRows()->map(fn ($c): array => ['code' => $c->code, 'label' => $c->label, 'months' => (int) $c->months])->values()->all(),
            'promotions' => $this->promotions($product->id),
            'countries' => $this->countries(),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function options(string $productId): array
    {
        $options = DB::table('configurable_options')->where(['product_id' => $productId, 'active' => true])->orderBy('sort')->get();
        $values = DB::table('configurable_option_values')->whereIn('configurable_option_id', $options->pluck('id'))->where('active', true)->orderBy('sort')->get()->groupBy('configurable_option_id');
        $prices = $this->prices->optionPrices($values->flatten()->pluck('id')->all());

        return $options->map(fn ($o): array => [
            'key' => $o->key, 'label' => $o->label, 'description' => $o->description, 'type' => $o->type, 'required' => (bool) $o->required, 'unit' => $o->unit,
            'min_quantity' => $o->min_quantity, 'max_quantity' => $o->max_quantity, 'step' => (int) $o->step,
            'plan_ids' => $o->plan_ids ? json_decode($o->plan_ids, true) : null,
            'values' => $values->get($o->id, collect())->map(fn ($v): array => [
                'value' => $v->value, 'label' => $v->label, 'is_default' => (bool) $v->is_default,
                'included' => ! ($prices[$v->id]['priced'] ?? false),
                'prices' => array_values(array_map(fn ($r): array => ['cycle' => $r->cycle, 'currency' => $r->currency,
                    'amount_minor' => self::minor($r->amount, $r->currency), 'setup_fee_minor' => self::minor($r->setup_fee, $r->currency)], $prices[$v->id]['rows'] ?? [])),
            ])->values()->all(),
        ])->values()->all();
    }

    /** @return list<array<string, mixed>> */
    private function addons(string $productId): array
    {
        $addons = DB::table('addons as a')->join('addon_product as ap', 'ap.addon_id', '=', 'a.id')->where('ap.product_id', $productId)
            ->where('a.status', 'active')->where('a.visibility', 'public')->orderBy('a.sort')->get(['a.*']);
        $prices = $this->prices->addonPrices($addons->pluck('id')->all());

        return $addons->map(fn ($a): array => [
            'slug' => $a->slug, 'name' => $a->name, 'description' => $a->description, 'billing' => $a->billing, 'max_quantity' => (int) $a->max_quantity,
            'prices' => array_values(array_map(fn ($r): array => ['cycle' => $r->cycle, 'currency' => $r->currency,
                'amount_minor' => self::minor($r->amount, $r->currency), 'setup_fee_minor' => self::minor($r->setup_fee, $r->currency)], $prices[$a->id] ?? [])),
        ])->values()->all();
    }

    /** Automatic promotions running now that could apply to this product. @return list<array<string, mixed>> */
    private function promotions(string $productId): array
    {
        return DB::table('coupons')->where(['active' => true, 'kind' => 'automatic'])
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->orderByDesc('priority')->get()
            ->filter(function ($c) use ($productId) {
                $to = json_decode((string) ($c->applies_to ?? 'null'), true) ?: [];

                return empty($to['products']) || in_array($productId, $to['products'], true);
            })
            ->map(fn ($c): array => ['name' => $c->name, 'description' => $c->description, 'type' => $c->type,
                'value' => $c->type === 'percent' ? rtrim(rtrim((string) $c->value, '0'), '.') : null, 'currency' => $c->currency, 'ends_at' => $c->ends_at,
                'cycles' => (json_decode((string) ($c->applies_to ?? 'null'), true) ?: [])['cycles'] ?? null, 'min_term_months' => $c->min_term_months])
            ->values()->all();
    }

    /** Countries with a tax rule or a pricing region, so the engine can show tax for them. @return list<array{code:string, name:string}> */
    public function countries(): array
    {
        $codes = DB::table('tax_rates')->where('active', true)->distinct()->pluck('country_code')->all();
        foreach (DB::table('pricing_regions')->where('active', true)->pluck('country_codes') as $list) {
            array_push($codes, ...(json_decode((string) $list, true) ?: []));
        }
        $codes = array_values(array_unique(array_map('strtoupper', $codes)));

        return DB::table('countries')->whereIn('code', $codes)->orderBy('name')->get(['code', 'name'])->map(fn ($c): array => ['code' => $c->code, 'name' => $c->name])->all();
    }

    private static function minor(string $amount, string $currency): int
    {
        return MoneyMath::toMinor(MoneyMath::of($amount, $currency));
    }
}

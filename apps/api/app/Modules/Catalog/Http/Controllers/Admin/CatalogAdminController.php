<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Controllers\Admin;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Core\Support\Money\MoneyMath;
use App\Modules\Catalog\Models\CatalogAttribute;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Models\PlanAttributeValue;
use App\Modules\Catalog\Models\PlanLocation;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductGroup;
use App\Modules\Catalog\Services\Attributes;
use App\Modules\Pricing\Models\PlanPrice;
use App\Modules\Pricing\Services\PriceBook;
use App\Modules\Pricing\Services\QuoteCalculator;
use App\Modules\Provisioning\Models\PlanResourceRequirement;
use App\Modules\Provisioning\Services\Availability;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Staff management of categories, products, plans (packages), plan attributes, plan prices, plan
 * locations and the resources one instance of a plan consumes. Every change is audited by the models.
 *
 * Prices are append-only in effect: changing a price closes the row in effect and opens a new one, so
 * orders and subscriptions keep pointing at the price they were sold at.
 */
final class CatalogAdminController
{
    public const MONEY = 'regex:/^\d{1,15}(\.\d{1,4})?$/';

    public const SLUG = 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    public function __construct(private readonly Attributes $attributes, private readonly Availability $availability) {}

    // ── Overview ──────────────────────────────────────────────────────────────

    public function overview(): JsonResponse
    {
        return ApiResponse::ok([
            'groups' => ProductGroup::query()->count(),
            'products' => Product::query()->selectRaw("count(*) filter (where status = 'active') as active, count(*) filter (where status = 'draft') as draft, count(*) as total")->first(),
            'plans' => Plan::query()->selectRaw("count(*) filter (where status = 'active') as active, count(*) as total")->first(),
            'missing_prices' => DB::table('plans as pl')->join('products as p', 'p.id', '=', 'pl.product_id')->where('pl.status', 'active')->where('p.status', 'active')
                ->where('pl.availability', '!=', 'quote')->where('p.quote_only', false)->where('p.kind', '!=', 'domain') // domains are priced per TLD
                ->whereNotExists(fn ($q) => $q->from('plan_prices')->whereColumn('plan_prices.plan_id', 'pl.id')->where('effective_from', '<=', now())->where(fn ($w) => $w->whereNull('effective_to')->orWhere('effective_to', '>', now())))
                ->get(['pl.id', 'pl.name', 'p.name as product', 'p.id as product_id']),
            'open_quote_requests' => DB::table('quote_requests')->whereIn('status', ['new', 'reviewing'])->count(),
            'active_promotions' => DB::table('coupons')->where('active', true)->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))->count(),
            'pools_unverified' => DB::table('capacity_pools')->where(fn ($q) => $q->whereNull('verified_at')->orWhere('verified_at', '<', now()->subDays(30)))->count(),
        ]);
    }

    // ── Categories ────────────────────────────────────────────────────────────

    public function groups(): JsonResponse
    {
        return ApiResponse::ok(ProductGroup::query()->withCount('products')->orderBy('sort')->orderBy('name')->get());
    }

    public function saveGroup(Request $request, ?string $group = null): JsonResponse
    {
        $model = $group ? ProductGroup::query()->findOrFail($group) : new ProductGroup;
        $data = $request->validate([
            'slug' => ['required', 'string', 'max:80', self::SLUG, Rule::unique('product_groups', 'slug')->ignore($model->id)],
            'name' => ['required', 'string', 'max:120'],
            'summary' => ['nullable', 'string', 'max:300'],
            'description' => ['nullable', 'string', 'max:2000'],
            'icon' => ['nullable', 'string', 'max:40'],
            'visible' => ['required', 'boolean'],
            'sort' => ['nullable', 'integer', 'min:0', 'max:10000'],
        ]);
        $model->fill(array_merge($data, ['sort' => $data['sort'] ?? $model->sort ?? 0]))->save();

        return $group ? ApiResponse::ok($model) : ApiResponse::created($model);
    }

    public function deleteGroup(string $group): JsonResponse
    {
        $model = ProductGroup::query()->findOrFail($group);
        if (Product::query()->where('product_group_id', $model->id)->exists()) {
            throw ApiException::make('catalog.group_in_use', 'Move or retire the products in this category first.', 409);
        }
        $model->delete();

        return ApiResponse::noContent();
    }

    // ── Products ──────────────────────────────────────────────────────────────

    public function products(Request $request): JsonResponse
    {
        $f = $request->validate(['search' => ['nullable', 'string', 'max:100'], 'status' => ['nullable', Rule::in(['draft', 'active', 'retired'])], 'group' => ['nullable', 'string', 'size:26']]);
        $rows = Product::query()->with('productGroup:id,name')->withCount(['plans', 'options', 'addons'])
            ->when($f['search'] ?? null, fn ($q, $s) => $q->where(fn ($w) => $w->where('name', 'ilike', '%'.addcslashes($s, '%_').'%')->orWhere('slug', 'ilike', '%'.addcslashes($s, '%_').'%')))
            ->when($f['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($f['group'] ?? null, fn ($q, $g) => $q->where('product_group_id', $g))
            ->orderBy('sort')->orderBy('name')->get();

        return ApiResponse::ok($rows);
    }

    public function product(string $product): JsonResponse
    {
        $p = Product::query()->with(['productGroup:id,name,slug', 'addons:id,slug,name'])->findOrFail($product);
        $plans = Plan::query()->where('product_id', $p->id)->orderBy('sort')->orderBy('name')->get();
        $ids = $plans->pluck('id')->all();
        $current = app(PriceBook::class)->planPrices($ids);

        return ApiResponse::ok([
            'product' => $p,
            'plans' => $plans->map(fn (Plan $plan) => $plan->toArray() + [
                'price_count' => count($current[$plan->id] ?? []),
                'locations' => $this->availability->forPlans([$plan->id], includeHidden: true)[$plan->id] ?? [],
            ]),
            'attribute_definitions' => $this->attributes->definitions($p->attribute_set),
            'sets' => Attributes::SETS,
        ]);
    }

    public function saveProduct(Request $request, ?string $product = null): JsonResponse
    {
        $model = $product ? Product::query()->findOrFail($product) : new Product;
        $data = $request->validate([
            'product_group_id' => ['nullable', 'string', 'exists:product_groups,id'],
            'slug' => ['required', 'string', 'max:80', self::SLUG, Rule::unique('products', 'slug')->ignore($model->id)],
            'name' => ['required', 'string', 'max:120'],
            'kind' => ['required', Rule::in(['hosting', 'server', 'email', 'domain', 'addon', 'service'])],
            'attribute_set' => ['required', Rule::in(array_keys(Attributes::SETS))],
            'summary' => ['required', 'string', 'max:300'],
            'description' => ['nullable', 'string', 'max:5000'],
            'status' => ['required', Rule::in(['draft', 'active', 'retired'])],
            'visibility' => ['required', Rule::in(['public', 'unlisted', 'hidden'])],
            'requires_domain' => ['required', 'boolean'],
            'requires_location' => ['required', 'boolean'],
            'quote_only' => ['required', 'boolean'],
            'tax_class' => ['required', 'string', 'max:40', 'regex:/^[a-z0-9_-]+$/'],
            'search_keywords' => ['nullable', 'string', 'max:500'],
            'sort' => ['nullable', 'integer', 'min:0', 'max:10000'],
        ]);
        if ($model->exists && $model->attribute_set !== $data['attribute_set'] && PlanAttributeValue::query()->whereIn('plan_id', $model->plans()->pluck('id'))->exists()) {
            throw ApiException::make('catalog.attribute_set_in_use', 'Plans of this product already have attribute values for its current type. Clear them before changing the type.', 409);
        }
        $model->fill(array_merge($data, ['sort' => $data['sort'] ?? $model->sort ?? 0, 'provisioning_type' => $model->provisioning_type ?? 'manual']))->save();

        return $product ? ApiResponse::ok($model) : ApiResponse::created($model);
    }

    // ── Plans ─────────────────────────────────────────────────────────────────

    public function plan(string $plan): JsonResponse
    {
        $p = Plan::query()->with('product:id,name,slug,attribute_set,requires_location,quote_only')->findOrFail($plan);
        $defs = $this->attributes->definitions($p->product->attribute_set);
        $values = PlanAttributeValue::query()->where('plan_id', $p->id)->get()->keyBy('catalog_attribute_id');

        return ApiResponse::ok([
            'plan' => $p,
            'attributes' => $defs->map(fn ($d) => ['definition' => $d, 'value' => $values->get($d->id)])->values(),
            'prices' => PlanPrice::query()->where('plan_id', $p->id)->orderBy('cycle')->orderBy('currency')->orderByDesc('effective_from')->get()
                ->map(fn (PlanPrice $r) => $this->priceRow($r)),
            'regions' => DB::table('pricing_regions')->orderBy('sort')->get(['id', 'code', 'name']),
            'cycles' => DB::table('billing_cycles')->orderBy('sort')->get(),
            'currencies' => config('nelsis.money.enabled_currencies'),
            'locations' => DB::table('locations as l')->leftJoin('plan_locations as pl', fn ($j) => $j->on('pl.location_id', '=', 'l.id')->where('pl.plan_id', '=', $p->id))
                ->orderBy('l.sort')->get(['l.id', 'l.code', 'l.city', 'l.country_code', 'l.status as location_status', 'pl.status', 'pl.sort']),
            'availability' => $this->availability->forPlans([$p->id], includeHidden: true)[$p->id] ?? [],
            'requirements' => PlanResourceRequirement::query()->where('plan_id', $p->id)->orderBy('resource')->get(['resource', 'units']),
            'resources' => DB::table('capacity_pools')->distinct()->orderBy('resource')->pluck('resource'),
        ]);
    }

    public function savePlan(Request $request, ?string $plan = null): JsonResponse
    {
        $model = $plan ? Plan::query()->findOrFail($plan) : new Plan;
        $data = $request->validate([
            'product_id' => [$model->exists ? 'prohibited' : 'required', 'string', 'exists:products,id'],
            'slug' => ['required', 'string', 'max:80', self::SLUG, Rule::unique('plans', 'slug')->where('product_id', $model->product_id ?? $request->input('product_id'))->ignore($model->id)],
            'name' => ['required', 'string', 'max:120'],
            'tagline' => ['nullable', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:2000'],
            'featured' => ['required', 'boolean'],
            'availability' => ['required', Rule::in(['available', 'limited', 'sold_out', 'quote'])],
            'status' => ['required', Rule::in(['draft', 'active', 'retired'])],
            'visibility' => ['required', Rule::in(['public', 'unlisted', 'hidden'])],
            'features' => ['nullable', 'array', 'max:20'],
            'features.*' => ['string', 'max:160'],
            'sort' => ['nullable', 'integer', 'min:0', 'max:10000'],
        ]);
        $model->fill(array_merge($data, ['features' => $data['features'] ?? $model->features ?? [], 'specs' => $model->specs ?? [], 'sort' => $data['sort'] ?? $model->sort ?? 0]))->save();

        return $plan ? ApiResponse::ok($model) : ApiResponse::created($model);
    }

    /** Replaces every attribute value of a plan. Unknown keys are refused; empty values clear. */
    public function saveAttributes(Request $request, string $plan): JsonResponse
    {
        $p = Plan::query()->with('product')->findOrFail($plan);
        $defs = CatalogAttribute::query()->where('attribute_set', $p->product->attribute_set)->get()->keyBy('key');
        $data = $request->validate([
            'values' => ['present', 'array'],
            'values.*.key' => ['required', 'string', Rule::in($defs->keys()->all())],
            'values.*.value' => ['nullable'],
            'values.*.unlimited' => ['nullable', 'boolean'],
            'values.*.display' => ['nullable', 'string', 'max:120'],
        ]);
        $errors = [];
        DB::transaction(function () use ($data, $defs, $p, &$errors) {
            foreach ($data['values'] as $i => $row) {
                $def = $defs[$row['key']];
                $raw = $row['value'] ?? null;
                $unlimited = (bool) ($row['unlimited'] ?? false);
                if (! $unlimited && ($raw === null || $raw === '' || $raw === [])) {
                    PlanAttributeValue::query()->where(['plan_id' => $p->id, 'catalog_attribute_id' => $def->id])->first()?->delete();

                    continue;
                }
                $attrs = ['value_number' => null, 'value_text' => null, 'value_bool' => null, 'value_list' => null, 'unlimited' => $unlimited, 'display' => ($row['display'] ?? null) ?: null];
                if (! $unlimited) {
                    switch ($def->data_type) {
                        case 'integer':
                        case 'decimal':
                            if (! is_numeric($raw) || ($def->data_type === 'integer' && (string) (int) $raw !== (string) $raw && ! preg_match('/^\d+$/', (string) $raw)) || $raw < 0) {
                                $errors["values.{$i}.value"] = ["{$def->label} must be a ".($def->data_type === 'integer' ? 'whole number' : 'number').'.'];

                                continue 2;
                            }
                            $attrs['value_number'] = (string) $raw;
                            break;
                        case 'boolean':
                            $attrs['value_bool'] = filter_var($raw, FILTER_VALIDATE_BOOL);
                            break;
                        case 'enum':
                            if (! in_array($raw, $def->options ?? [], true)) {
                                $errors["values.{$i}.value"] = ["{$def->label} must be one of: ".implode(', ', $def->options ?? []).'.'];

                                continue 2;
                            }
                            $attrs['value_text'] = $raw;
                            break;
                        case 'list':
                            $list = is_array($raw) ? $raw : array_map('trim', explode(',', (string) $raw));
                            $attrs['value_list'] = array_values(array_filter(array_map(fn ($v) => mb_substr((string) $v, 0, 80), $list), fn ($v) => $v !== ''));
                            break;
                        default:
                            $attrs['value_text'] = mb_substr((string) $raw, 0, 500);
                    }
                }
                PlanAttributeValue::query()->updateOrCreate(['plan_id' => $p->id, 'catalog_attribute_id' => $def->id], $attrs);
            }
            if ($errors) {
                throw ApiException::make('validation.failed', 'Some attribute values are not valid.', 422, ['errors' => $errors]);
            }
        });
        $p->touch(); // revalidates the website catalog pages

        return ApiResponse::ok($this->attributes->forPlans([$p->id])[$p->id] ?? []);
    }

    /**
     * Sets a price: the row in effect for the same plan, region, cycle and currency ends when the new
     * one starts. With effective_to and regular_amount the new row is a promotional price window that
     * sits on top of the regular price and falls back to it when it ends.
     */
    public function setPrice(Request $request, string $plan): JsonResponse
    {
        $p = Plan::query()->findOrFail($plan);
        $data = $request->validate([
            'cycle' => ['required', 'string', 'exists:billing_cycles,code'],
            'currency' => ['required', Rule::in((array) config('nelsis.money.enabled_currencies'))],
            'pricing_region_id' => ['nullable', 'string', 'exists:pricing_regions,id'],
            'amount' => ['required', 'string', self::MONEY],
            'setup_fee' => ['nullable', 'string', self::MONEY],
            'regular_amount' => ['nullable', 'string', self::MONEY],
            'label' => ['nullable', 'string', 'max:120'],
            'effective_from' => ['nullable', 'date'],
            'effective_to' => ['nullable', 'date', 'after:effective_from'],
        ]);
        $from = isset($data['effective_from']) ? CarbonImmutable::parse($data['effective_from']) : CarbonImmutable::now();
        $to = isset($data['effective_to']) ? CarbonImmutable::parse($data['effective_to']) : null;
        if ($from->lt(now()->subMinutes(5))) {
            throw ApiException::make('pricing.backdated', 'Prices cannot start in the past; past sales keep the price they were sold at.', 422);
        }
        if (isset($data['regular_amount']) && BigDecimal::of($data['regular_amount'])->compareTo($data['amount']) <= 0) {
            throw ApiException::make('validation.failed', 'The regular price must be higher than the promotional price.', 422, ['errors' => ['regular_amount' => ['The regular price must be higher than the promotional price.']]]);
        }
        $promo = $to !== null;
        $row = DB::transaction(function () use ($p, $data, $from, $to, $promo) {
            $scope = fn ($q) => $q->where(['plan_id' => $p->id, 'cycle' => $data['cycle'], 'currency' => $data['currency']])
                ->where(fn ($w) => isset($data['pricing_region_id']) ? $w->where('pricing_region_id', $data['pricing_region_id']) : $w->whereNull('pricing_region_id'));
            if (! $promo) {
                // close the open-ended regular row(s) in effect at the start time
                PlanPrice::query()->tap($scope)->whereNull('effective_to')->where('effective_from', '<', $from)->get()
                    ->each(fn (PlanPrice $r) => $r->update(['effective_to' => $from]));
                // a regular price already scheduled from the same moment is replaced
                PlanPrice::query()->tap($scope)->where('effective_from', $from)->whereNull('effective_to')->get()->each->delete();
            } elseif (PlanPrice::query()->tap($scope)->whereNotNull('effective_to')->where('effective_from', '<', $to)->where('effective_to', '>', $from)->exists()) {
                throw ApiException::make('pricing.window_overlap', 'Another promotional price overlaps this period.', 409);
            }

            return PlanPrice::query()->create([
                'plan_id' => $p->id, 'pricing_region_id' => $data['pricing_region_id'] ?? null, 'cycle' => $data['cycle'], 'currency' => $data['currency'],
                'amount' => $data['amount'], 'setup_fee' => $data['setup_fee'] ?? '0', 'regular_amount' => $data['regular_amount'] ?? null,
                'label' => $data['label'] ?? null, 'effective_from' => $from, 'effective_to' => $to,
            ]);
        });

        return ApiResponse::created($this->priceRow($row));
    }

    /** Only a price that has not started yet can be removed. Ending a current price is done by setting a new one. */
    public function deletePrice(string $plan, string $price): JsonResponse
    {
        $row = PlanPrice::query()->where('plan_id', $plan)->findOrFail($price);
        if ($row->effective_from->lte(now())) {
            throw ApiException::make('pricing.price_started', 'This price has already been in effect, so it stays on record. Set a new price instead.', 409);
        }
        $row->delete();

        return ApiResponse::noContent();
    }

    /** Ends a running promotional price window now (the regular price applies again). */
    public function endPrice(string $plan, string $price): JsonResponse
    {
        $row = PlanPrice::query()->where('plan_id', $plan)->findOrFail($price);
        if ($row->effective_to === null || $row->effective_to->lte(now()) || $row->effective_from->gt(now())) {
            throw ApiException::make('pricing.not_running', 'Only a running promotional price can be ended early.', 409);
        }
        // Timestamps are stored to the second, so a window must end at least a second after it starts.
        $row->update(['effective_to' => CarbonImmutable::now()->max($row->effective_from->addSecond())]);

        return ApiResponse::ok($this->priceRow($row));
    }

    /** Replaces the plan's locations: status per location; locations left out are removed. */
    public function saveLocations(Request $request, string $plan): JsonResponse
    {
        $p = Plan::query()->findOrFail($plan);
        $data = $request->validate([
            'locations' => ['present', 'array'],
            'locations.*.location_id' => ['required', 'string', 'distinct', 'exists:locations,id'],
            'locations.*.status' => ['required', Rule::in(['available', 'limited', 'sold_out', 'hidden'])],
        ]);
        DB::transaction(function () use ($p, $data) {
            $keep = array_column($data['locations'], 'location_id');
            PlanLocation::query()->where('plan_id', $p->id)->whereNotIn('location_id', $keep)->get()->each->delete();
            foreach ($data['locations'] as $i => $l) {
                PlanLocation::query()->updateOrCreate(['plan_id' => $p->id, 'location_id' => $l['location_id']], ['status' => $l['status'], 'sort' => $i]);
            }
        });
        $p->touch();

        return ApiResponse::ok($this->availability->forPlans([$p->id], includeHidden: true)[$p->id] ?? []);
    }

    /** Replaces the resources one instance of the plan consumes from capacity pools. */
    public function saveRequirements(Request $request, string $plan): JsonResponse
    {
        $p = Plan::query()->findOrFail($plan);
        $data = $request->validate([
            'requirements' => ['present', 'array', 'max:12'],
            'requirements.*.resource' => ['required', 'string', 'distinct', 'max:60', 'regex:/^[a-z0-9_:.-]+$/'],
            'requirements.*.units' => ['required', 'integer', 'min:1', 'max:1000000'],
        ]);
        DB::transaction(function () use ($p, $data) {
            PlanResourceRequirement::query()->where('plan_id', $p->id)->whereNotIn('resource', array_column($data['requirements'], 'resource'))->get()->each->delete();
            foreach ($data['requirements'] as $r) {
                PlanResourceRequirement::query()->updateOrCreate(['plan_id' => $p->id, 'resource' => $r['resource']], ['units' => $r['units']]);
            }
        });

        return ApiResponse::ok(PlanResourceRequirement::query()->where('plan_id', $p->id)->orderBy('resource')->get(['resource', 'units']));
    }

    /** Staff preview of the pricing engine, optionally as an organisation (to check contract prices). */
    public function previewQuote(Request $request, QuoteCalculator $calculator): JsonResponse
    {
        $data = $request->validate([
            'plan_id' => ['required', 'string', 'exists:plans,id'], 'cycle' => ['required', 'string'], 'currency' => ['required', 'string', 'size:3'],
            'location' => ['nullable', 'string'], 'options' => ['nullable', 'array'], 'addons' => ['nullable', 'array'], 'addons.*.slug' => ['required', 'string'],
            'addons.*.quantity' => ['nullable', 'integer', 'min:1'], 'promo_code' => ['nullable', 'string', 'max:40'], 'country' => ['nullable', 'string', 'size:2'],
            'quantity' => ['nullable', 'integer', 'min:1', 'max:'.QuoteCalculator::MAX_QUANTITY], 'organization_id' => ['nullable', 'string', 'exists:organizations,id'],
        ]);

        return ApiResponse::ok($calculator->quote($data));
    }

    /** @return array<string, mixed> */
    private function priceRow(PlanPrice $r): array
    {
        $now = now();
        $state = match (true) {
            $r->effective_from->gt($now) => 'scheduled',
            $r->effective_to !== null && $r->effective_to->lte($now) => 'ended',
            default => 'current',
        };

        return [
            'id' => $r->id, 'cycle' => $r->cycle, 'currency' => $r->currency, 'pricing_region_id' => $r->pricing_region_id,
            'amount' => MoneyMath::toDecimalString($r->amount), 'setup_fee' => MoneyMath::toDecimalString($r->setup_fee),
            'regular_amount' => $r->regular_amount ? MoneyMath::toDecimalString($r->regular_amount) : null,
            'label' => $r->label, 'effective_from' => $r->effective_from->toIso8601String(), 'effective_to' => $r->effective_to?->toIso8601String(),
            'promotional' => $r->effective_to !== null && $r->regular_amount !== null, 'state' => $state,
        ];
    }
}

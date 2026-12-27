<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Controllers;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Modules\Catalog\Models\QuoteRequest;
use App\Modules\Catalog\Notifications\QuoteRequested;
use App\Modules\Catalog\Services\Attributes;
use App\Modules\Catalog\Services\CatalogSearch;
use App\Modules\Catalog\Services\ProductCatalog;
use App\Modules\Identity\Models\User;
use App\Modules\Pricing\Services\QuoteCalculator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Public catalog endpoints for the configuration wizard, comparison, search, recommendation, live
 * price quotes and custom quote requests. A signed-in customer may pass organization_id to see their
 * organisation's contract prices and have per-customer promotion rules checked.
 */
final class PublicPricingController
{
    public function __construct(
        private readonly ProductCatalog $catalog,
        private readonly CatalogSearch $search,
        private readonly QuoteCalculator $calculator,
    ) {}

    public function product(string $slug): JsonResponse
    {
        return ApiResponse::ok($this->catalog->detail($slug) ?? throw ApiException::make('catalog.product_not_found', 'Unknown product.', 404));
    }

    public function quote(Request $request): JsonResponse
    {
        $data = $request->validate([
            'plan_id' => ['required_without:plan', 'nullable', 'string', 'size:26'],
            'product' => ['required_with:plan', 'nullable', 'string', 'max:80'],
            'plan' => ['nullable', 'string', 'max:80'],
            'cycle' => ['required', 'string', 'max:20'],
            'currency' => ['required', 'string', 'size:3'],
            'location' => ['nullable', 'string', 'max:20'],
            'options' => ['nullable', 'array', 'max:30'],
            'options.*' => ['nullable'],
            'addons' => ['nullable', 'array', 'max:20'],
            'addons.*.slug' => ['required', 'string', 'max:80'],
            'addons.*.quantity' => ['nullable', 'integer', 'min:1', 'max:100'],
            'promo_code' => ['nullable', 'string', 'max:40'],
            'country' => ['nullable', 'string', 'size:2'],
            'region' => ['nullable', 'string', 'max:60'],
            'quantity' => ['nullable', 'integer', 'min:1', 'max:'.QuoteCalculator::MAX_QUANTITY],
            'organization_id' => ['nullable', 'string', 'size:26'],
        ]);
        if (empty($data['plan_id'])) {
            $data['plan_id'] = (string) DB::table('plans as pl')->join('products as p', 'p.id', '=', 'pl.product_id')
                ->where(['p.slug' => $data['product'], 'pl.slug' => $data['plan']])->value('pl.id');
            if ($data['plan_id'] === '') {
                throw ApiException::make('catalog.plan_not_found', 'Unknown plan.', 404);
            }
        }
        foreach ($data['options'] ?? [] as $k => $v) {
            if (! is_scalar($v) && $v !== null) {
                throw ApiException::make('validation.failed', 'Option values must be simple values.', 422, ['errors' => ["options.{$k}" => ['Option values must be simple values.']]]);
            }
        }
        $data['organization_id'] = $this->organization($request, $data['organization_id'] ?? null);

        return ApiResponse::ok($this->calculator->quote($data));
    }

    public function compare(Request $request): JsonResponse
    {
        $data = $request->validate([
            'plans' => ['required', 'string', 'max:200'],
            'currency' => ['nullable', 'string', 'size:3'],
        ]);
        $ids = array_values(array_unique(array_filter(explode(',', $data['plans']))));
        if (count($ids) < 2 || count($ids) > 4) {
            throw ApiException::make('validation.failed', 'Compare between 2 and 4 plans.', 422, ['errors' => ['plans' => ['Compare between 2 and 4 plans.']]]);
        }

        return ApiResponse::ok($this->search->compare($ids, $this->currency($data['currency'] ?? null)));
    }

    public function search(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'type' => ['nullable', Rule::in(array_keys(Attributes::SETS))],
            'currency' => ['nullable', 'string', 'size:3'],
            'location' => ['nullable', 'string', 'max:20'],
            'max_monthly' => ['nullable', 'integer', 'min:0'],
            'sort' => ['nullable', Rule::in(['relevance', 'price', 'price_desc'])],
            'filters' => ['nullable', 'array', 'max:12'],
            'filters.*.min' => ['nullable', 'numeric'],
            'filters.*.max' => ['nullable', 'numeric'],
        ]);
        $cur = $this->currency($data['currency'] ?? null);
        $results = $this->search->search((string) ($data['q'] ?? ''), $data['type'] ?? null, $data['filters'] ?? [], isset($data['max_monthly']) ? (int) $data['max_monthly'] : null, $cur, $data['location'] ?? null, $data['sort'] ?? 'relevance');

        // Facets: filterable numeric attributes of the chosen type, with the range present in the catalogue.
        $facets = [];
        if ($data['type'] ?? null) {
            $all = $this->search->plans(['set' => $data['type'], 'currency' => $cur]);
            foreach (DB::table('catalog_attributes')->where(['attribute_set' => $data['type'], 'filterable' => true])->whereIn('data_type', ['integer', 'decimal'])->orderBy('sort')->get() as $d) {
                $nums = array_filter(array_map(fn ($p) => Attributes::amount($p['attributes'], $d->key), $all), fn ($n) => $n !== null && is_finite($n));
                if ($nums) {
                    $facets[] = ['key' => $d->key, 'label' => $d->label, 'unit' => $d->unit, 'min' => min($nums), 'max' => max($nums)];
                }
            }
        }

        return ApiResponse::ok(array_map(fn ($p) => array_diff_key($p, ['score' => true]), $results), ['facets' => $facets, 'currency' => $cur, 'total' => count($results)]);
    }

    public function recommend(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys(CatalogSearch::NEEDS))],
            'needs' => ['nullable', 'array'],
            'needs.*' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'currency' => ['nullable', 'string', 'size:3'],
            'budget_monthly' => ['nullable', 'integer', 'min:0'],
            'location' => ['nullable', 'string', 'max:20'],
        ]);

        return ApiResponse::ok($this->search->recommend($data['type'], $data['needs'] ?? [], $this->currency($data['currency'] ?? null), isset($data['budget_monthly']) ? (int) $data['budget_monthly'] : null, $data['location'] ?? null));
    }

    /** Custom configuration / enterprise pricing request. */
    public function requestQuote(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'string', 'email:rfc', 'max:254'],
            'company' => ['nullable', 'string', 'max:160'],
            'phone' => ['nullable', 'string', 'max:40'],
            'product' => ['nullable', 'string', 'max:80'],
            'plan' => ['nullable', 'string', 'max:80'],
            'configuration' => ['nullable', 'array', 'max:40'],
            'requirements' => ['required', 'string', 'min:20', 'max:5000'],
            'currency' => ['nullable', 'string', 'size:3'],
            'organization_id' => ['nullable', 'string', 'size:26'],
            'client_ip' => ['nullable', 'ip'],
            'website' => ['nullable', 'max:0'], // honeypot: people leave it empty
        ]);
        $product = ($data['product'] ?? null) ? DB::table('products')->where('slug', $data['product'])->where('visibility', '!=', 'hidden')->first(['id', 'name']) : null;
        $plan = $product && ($data['plan'] ?? null) ? DB::table('plans')->where(['product_id' => $product->id, 'slug' => $data['plan']])->first(['id', 'name']) : null;
        $orgId = $this->organization($request, $data['organization_id'] ?? null);

        $quote = QuoteRequest::query()->create([
            'number' => 'Q-'.now()->format('ymd').'-'.Str::upper(Str::random(5)),
            'organization_id' => $orgId, 'user_id' => $orgId ? $request->user('sanctum')?->getKey() : null,
            'contact_name' => $data['name'], 'contact_email' => Str::lower($data['email']), 'company' => $data['company'] ?? null, 'phone' => $data['phone'] ?? null,
            'product_id' => $product?->id, 'plan_id' => $plan?->id, 'configuration' => $data['configuration'] ?? null,
            'requirements' => $data['requirements'], 'currency' => $this->currency($data['currency'] ?? null), 'status' => 'new',
            'ip_address' => $data['client_ip'] ?? $request->ip(),
        ]);
        if ($inbox = config('nelsis.notifications.sales_email')) {
            Notification::route('mail', $inbox)->notify(new QuoteRequested($quote, $product?->name, $plan?->name));
        }

        return ApiResponse::accepted(['reference' => $quote->number]);
    }

    private function currency(?string $currency): string
    {
        $cur = strtoupper($currency ?: (string) config('nelsis.money.default_currency'));
        if (! in_array($cur, (array) config('nelsis.money.enabled_currencies'), true)) {
            throw ApiException::make('currency.unsupported', "Prices are not available in {$cur}.", 422);
        }

        return $cur;
    }

    /** The organisation id only when a signed-in customer belongs to it; otherwise null. */
    private function organization(Request $request, ?string $orgId): ?string
    {
        if (! $orgId) {
            return null;
        }
        $user = $request->user('sanctum');
        if (! $user instanceof User) {
            return null;
        }

        return DB::table('organization_members')->where(['organization_id' => $orgId, 'user_id' => $user->getKey()])->exists() ? $orgId : null;
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Controllers\Admin;

use App\Core\Exceptions\ApiException;
use App\Core\Http\ApiResponse;
use App\Core\Support\Money\MoneyMath;
use App\Modules\Catalog\Models\Addon;
use App\Modules\Catalog\Models\AddonPrice;
use App\Modules\Catalog\Models\CatalogAttribute;
use App\Modules\Catalog\Models\ConfigurableOption;
use App\Modules\Catalog\Models\ConfigurableOptionValue;
use App\Modules\Catalog\Services\Attributes;
use App\Modules\Pricing\Models\OptionPrice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Staff management of configurable options (with values and prices), add-ons (with prices and the
 * products that offer them) and package attribute definitions.
 */
final class ConfigurationAdminController
{
    // ── Configurable options ──────────────────────────────────────────────────

    public function options(string $product): JsonResponse
    {
        $options = ConfigurableOption::query()->where('product_id', $product)->orderBy('sort')->get();
        $values = ConfigurableOptionValue::query()->whereIn('configurable_option_id', $options->pluck('id'))->orderBy('sort')->get()->groupBy('configurable_option_id');
        $prices = OptionPrice::query()->whereIn('configurable_option_value_id', $values->flatten()->pluck('id'))->get()->groupBy('configurable_option_value_id');

        return ApiResponse::ok($options->map(fn (ConfigurableOption $o) => $o->toArray() + [
            'values' => $values->get($o->id, collect())->map(fn (ConfigurableOptionValue $v) => $v->toArray() + [
                'prices' => $prices->get($v->id, collect())->map(fn (OptionPrice $p) => [
                    'cycle' => $p->cycle, 'currency' => $p->currency, 'amount' => MoneyMath::toDecimalString($p->amount), 'setup_fee' => MoneyMath::toDecimalString($p->setup_fee),
                ])->values(),
            ])->values(),
        ])->values());
    }

    /** Creates or replaces an option with all its values and prices. Values left out are removed. */
    public function saveOption(Request $request, ?string $option = null): JsonResponse
    {
        $model = $option ? ConfigurableOption::query()->findOrFail($option) : new ConfigurableOption;
        $productId = $model->product_id ?? $request->input('product_id');
        $data = $request->validate([
            'product_id' => [$model->exists ? 'prohibited' : 'required', 'string', 'exists:products,id'],
            'key' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9_]+$/', Rule::unique('configurable_options', 'key')->where('product_id', $productId)->ignore($model->id)],
            'label' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:300'],
            'type' => ['required', Rule::in(['select', 'quantity', 'boolean'])],
            'required' => ['required', 'boolean'],
            'active' => ['required', 'boolean'],
            'unit' => ['nullable', 'string', 'max:20'],
            'min_quantity' => ['nullable', 'integer', 'min:0', 'required_if:type,quantity'],
            'max_quantity' => ['nullable', 'integer', 'gte:min_quantity', 'required_if:type,quantity'],
            'step' => ['nullable', 'integer', 'min:1'],
            'plan_ids' => ['nullable', 'array'],
            'plan_ids.*' => ['string', Rule::exists('plans', 'id')->where('product_id', $productId)],
            'sort' => ['nullable', 'integer', 'min:0'],
            'values' => ['required', 'array', 'min:1', 'max:50'],
            'values.*.value' => ['required', 'string', 'max:80', 'distinct', 'regex:/^[A-Za-z0-9_.-]+$/'],
            'values.*.label' => ['required', 'string', 'max:120'],
            'values.*.is_default' => ['nullable', 'boolean'],
            'values.*.active' => ['nullable', 'boolean'],
            'values.*.metadata' => ['nullable', 'array'],
            'values.*.prices' => ['nullable', 'array', 'max:40'],
            'values.*.prices.*.cycle' => ['required', 'string', 'exists:billing_cycles,code'],
            'values.*.prices.*.currency' => ['required', Rule::in((array) config('nelsis.money.enabled_currencies'))],
            'values.*.prices.*.amount' => ['required', 'string', CatalogAdminController::MONEY],
            'values.*.prices.*.setup_fee' => ['nullable', 'string', CatalogAdminController::MONEY],
        ]);
        if (in_array($data['type'], ['quantity', 'boolean'], true) && count($data['values']) !== 1) {
            throw ApiException::make('validation.failed', 'Quantity and yes/no options have exactly one value, which carries the price.', 422, ['errors' => ['values' => ['Quantity and yes/no options have exactly one value.']]]);
        }
        if (count(array_filter($data['values'], fn ($v) => $v['is_default'] ?? false)) > 1) {
            throw ApiException::make('validation.failed', 'Only one value can be the default.', 422, ['errors' => ['values' => ['Only one value can be the default.']]]);
        }
        foreach ($data['values'] as $i => $v) {
            $seen = [];
            foreach ($v['prices'] ?? [] as $p) {
                $k = $p['cycle'].'|'.$p['currency'];
                if (isset($seen[$k])) {
                    throw ApiException::make('validation.failed', 'Each value can have one price per billing period and currency.', 422, ['errors' => ["values.{$i}.prices" => ['Duplicate billing period and currency.']]]);
                }
                $seen[$k] = true;
            }
        }

        DB::transaction(function () use ($model, $data) {
            $model->fill(collect($data)->except('values')->all() + ['step' => $data['step'] ?? 1, 'sort' => $data['sort'] ?? ($model->sort ?? 0)])->save();
            $keep = array_column($data['values'], 'value');
            ConfigurableOptionValue::query()->where('configurable_option_id', $model->id)->whereNotIn('value', $keep)->get()->each->delete();
            foreach ($data['values'] as $i => $v) {
                $value = ConfigurableOptionValue::query()->updateOrCreate(['configurable_option_id' => $model->id, 'value' => $v['value']], [
                    'label' => $v['label'], 'is_default' => (bool) ($v['is_default'] ?? false), 'active' => (bool) ($v['active'] ?? true), 'metadata' => $v['metadata'] ?? null, 'sort' => $i,
                ]);
                $keys = [];
                foreach ($v['prices'] ?? [] as $p) {
                    OptionPrice::query()->updateOrCreate(['configurable_option_value_id' => $value->id, 'cycle' => $p['cycle'], 'currency' => $p['currency']],
                        ['amount' => $p['amount'], 'setup_fee' => $p['setup_fee'] ?? '0']);
                    $keys[] = $p['cycle'].'|'.$p['currency'];
                }
                OptionPrice::query()->where('configurable_option_value_id', $value->id)->get()
                    ->reject(fn (OptionPrice $p) => in_array($p->cycle.'|'.$p->currency, $keys, true))->each->delete();
            }
        });

        return $option ? ApiResponse::ok($model->fresh()) : ApiResponse::created($model->fresh());
    }

    public function deleteOption(string $option): JsonResponse
    {
        ConfigurableOption::query()->findOrFail($option)->delete();

        return ApiResponse::noContent();
    }

    // ── Add-ons ───────────────────────────────────────────────────────────────

    public function addons(): JsonResponse
    {
        $addons = Addon::query()->with('products:id,name,slug')->orderBy('sort')->orderBy('name')->get();
        $prices = AddonPrice::query()->whereIn('addon_id', $addons->pluck('id'))->get()->groupBy('addon_id');

        return ApiResponse::ok($addons->map(fn (Addon $a) => $a->toArray() + [
            'prices' => $prices->get($a->id, collect())->map(fn (AddonPrice $p) => ['cycle' => $p->cycle, 'currency' => $p->currency, 'amount' => $this->dec($p->amount), 'setup_fee' => $this->dec($p->setup_fee)])->values(),
        ]));
    }

    public function saveAddon(Request $request, ?string $addon = null): JsonResponse
    {
        $model = $addon ? Addon::query()->findOrFail($addon) : new Addon;
        $data = $request->validate([
            'slug' => ['required', 'string', 'max:80', CatalogAdminController::SLUG, Rule::unique('addons', 'slug')->ignore($model->id)],
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'billing' => ['required', Rule::in(['recurring', 'one_time'])],
            'status' => ['required', Rule::in(['draft', 'active', 'retired'])],
            'visibility' => ['required', Rule::in(['public', 'unlisted', 'hidden'])],
            'max_quantity' => ['required', 'integer', 'min:1', 'max:100'],
            'tax_class' => ['required', 'string', 'max:40', 'regex:/^[a-z0-9_-]+$/'],
            'sort' => ['nullable', 'integer', 'min:0'],
            'product_ids' => ['present', 'array'],
            'product_ids.*' => ['string', 'distinct', 'exists:products,id'],
            'prices' => ['present', 'array', 'max:40'],
            'prices.*.cycle' => ['nullable', 'string', 'exists:billing_cycles,code'],
            'prices.*.currency' => ['required', Rule::in((array) config('nelsis.money.enabled_currencies'))],
            'prices.*.amount' => ['required', 'string', CatalogAdminController::MONEY],
            'prices.*.setup_fee' => ['nullable', 'string', CatalogAdminController::MONEY],
        ]);
        $seen = [];
        foreach ($data['prices'] as $i => $p) {
            if (($data['billing'] === 'one_time') !== ($p['cycle'] === null)) {
                throw ApiException::make('validation.failed', $data['billing'] === 'one_time' ? 'One-time add-ons have one price per currency, without a billing period.' : 'Recurring add-on prices need a billing period.', 422, ['errors' => ["prices.{$i}.cycle" => ['Billing period does not match the add-on type.']]]);
            }
            $k = ($p['cycle'] ?? '').'|'.$p['currency'];
            if (isset($seen[$k])) {
                throw ApiException::make('validation.failed', 'One price per billing period and currency.', 422, ['errors' => ["prices.{$i}" => ['Duplicate price.']]]);
            }
            $seen[$k] = true;
        }
        DB::transaction(function () use ($model, $data) {
            $model->fill(collect($data)->except(['product_ids', 'prices'])->all() + ['sort' => $data['sort'] ?? ($model->sort ?? 0)])->save();
            $model->products()->sync($data['product_ids']);
            $existing = AddonPrice::query()->where('addon_id', $model->id)->get()->keyBy(fn ($p) => ($p->cycle ?? '').'|'.$p->currency);
            foreach ($data['prices'] as $p) {
                $k = ($p['cycle'] ?? '').'|'.$p['currency'];
                $row = $existing->pull($k) ?? new AddonPrice(['addon_id' => $model->id, 'cycle' => $p['cycle'], 'currency' => $p['currency']]);
                $row->fill(['amount' => $p['amount'], 'setup_fee' => $p['setup_fee'] ?? '0'])->save();
            }
            $existing->each->delete();
        });

        return $addon ? ApiResponse::ok($model->fresh()) : ApiResponse::created($model->fresh());
    }

    public function deleteAddon(string $addon): JsonResponse
    {
        Addon::query()->findOrFail($addon)->delete();

        return ApiResponse::noContent();
    }

    // ── Attribute definitions ─────────────────────────────────────────────────

    public function attributes(Request $request): JsonResponse
    {
        $set = $request->validate(['set' => ['nullable', Rule::in(array_keys(Attributes::SETS))]])['set'] ?? null;

        return ApiResponse::ok(CatalogAttribute::query()->when($set, fn ($q) => $q->where('attribute_set', $set))
            ->withCount(['values' => fn ($q) => $q])->orderBy('attribute_set')->orderBy('sort')->get(), ['sets' => Attributes::SETS]);
    }

    public function saveAttribute(Request $request, ?string $attribute = null): JsonResponse
    {
        $model = $attribute ? CatalogAttribute::query()->findOrFail($attribute) : new CatalogAttribute;
        $set = $model->attribute_set ?? $request->input('attribute_set');
        $data = $request->validate([
            'attribute_set' => [$model->exists ? 'prohibited' : 'required', Rule::in(array_keys(Attributes::SETS))],
            'key' => [$model->exists ? 'prohibited' : 'required', 'string', 'max:60', 'regex:/^[a-z0-9_]+$/', Rule::unique('catalog_attributes', 'key')->where('attribute_set', $set)],
            'label' => ['required', 'string', 'max:120'],
            'data_type' => [$model->exists ? 'prohibited' : 'required', Rule::in(['integer', 'decimal', 'text', 'boolean', 'enum', 'list'])],
            'unit' => ['nullable', 'string', 'max:20'],
            'options' => ['nullable', 'array', 'max:30', Rule::requiredIf(fn () => ($model->data_type ?? $request->input('data_type')) === 'enum')],
            'options.*' => ['string', 'max:80', 'distinct'],
            'help' => ['nullable', 'string', 'max:300'],
            'filterable' => ['required', 'boolean'],
            'comparable' => ['required', 'boolean'],
            'highlight' => ['required', 'boolean'],
            'sort' => ['nullable', 'integer', 'min:0'],
        ]);
        if ($model->exists && $model->data_type === 'enum' && isset($data['options'])) {
            $used = DB::table('plan_attribute_values')->where('catalog_attribute_id', $model->id)->whereNotNull('value_text')->distinct()->pluck('value_text')->all();
            $removed = array_diff($used, $data['options']);
            if ($removed) {
                throw ApiException::make('catalog.attribute_option_in_use', 'Plans still use: '.implode(', ', $removed).'. Change those plans first.', 409);
            }
        }
        $model->fill(array_merge($data, ['sort' => $data['sort'] ?? ($model->sort ?? 0)]))->save();

        return $attribute ? ApiResponse::ok($model) : ApiResponse::created($model);
    }

    public function deleteAttribute(string $attribute): JsonResponse
    {
        $model = CatalogAttribute::query()->findOrFail($attribute);
        if (DB::table('plan_attribute_values')->where('catalog_attribute_id', $model->id)->exists()) {
            throw ApiException::make('catalog.attribute_in_use', 'Plans have values for this attribute. Clear them before deleting it.', 409);
        }
        $model->delete();

        return ApiResponse::noContent();
    }

    private function dec(string $amount): string
    {
        return rtrim(rtrim($amount, '0'), '.') === '' ? '0' : (str_contains($amount, '.') ? rtrim(rtrim($amount, '0'), '.') : $amount);
    }
}

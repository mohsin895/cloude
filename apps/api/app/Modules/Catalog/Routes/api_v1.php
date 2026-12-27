<?php

declare(strict_types=1);

use App\Modules\Catalog\Http\Controllers\Admin\CatalogAdminController;
use App\Modules\Catalog\Http\Controllers\Admin\ConfigurationAdminController;
use App\Modules\Catalog\Http\Controllers\Admin\QuoteRequestAdminController;
use App\Modules\Catalog\Http\Controllers\PublicCatalogController;
use App\Modules\Catalog\Http\Controllers\PublicPricingController;
use App\Modules\Pricing\Http\Controllers\Admin\PricingAdminController;
use App\Modules\Provisioning\Http\Controllers\Admin\CapacityAdminController;
use Illuminate\Support\Facades\Route;

Route::prefix('public')->as('public.')->group(function () {
    Route::get('categories', [PublicCatalogController::class, 'categories'])->name('categories');
    Route::get('categories/{slug}/plans', [PublicCatalogController::class, 'plans'])
        ->where('slug', '[a-z0-9-]+')->name('categories.plans');

    Route::get('products/{slug}', [PublicPricingController::class, 'product'])->where('slug', '[a-z0-9-]+')->name('products.show');
    Route::get('catalog/search', [PublicPricingController::class, 'search'])->middleware('throttle:catalog')->name('catalog.search');
    Route::get('catalog/compare', [PublicPricingController::class, 'compare'])->middleware('throttle:catalog')->name('catalog.compare');
    Route::post('catalog/recommend', [PublicPricingController::class, 'recommend'])->middleware('throttle:catalog')->name('catalog.recommend');
    Route::post('pricing/quote', [PublicPricingController::class, 'quote'])->middleware('throttle:pricing')->name('pricing.quote');
    Route::post('quote-requests', [PublicPricingController::class, 'requestQuote'])->middleware(['site.key', 'throttle:public-forms'])->name('quote-requests.store');
});

/*
 * Staff catalog administration. Reads need catalog.view; product, plan, option, add-on and attribute
 * changes need catalog.manage; prices, cycles, regions, tax, promotions and contract prices need
 * pricing.manage; capacity needs capacity.manage; quote requests need quotes.manage.
 */
Route::prefix('staff/catalog')->as('staff.catalog.')->middleware(['auth:sanctum', 'actor:staff', 'staff.ip', 'staff.mfa', 'staff.activity'])->group(function () {
    $catalog = CatalogAdminController::class;
    $config = ConfigurationAdminController::class;
    $pricing = PricingAdminController::class;
    $capacity = CapacityAdminController::class;
    $quotes = QuoteRequestAdminController::class;

    Route::middleware('permission:catalog.view')->group(function () use ($catalog, $config, $pricing, $capacity) {
        Route::get('overview', [$catalog, 'overview'])->name('overview');
        Route::get('groups', [$catalog, 'groups'])->name('groups');
        Route::get('products', [$catalog, 'products'])->name('products');
        Route::get('products/{product}', [$catalog, 'product'])->name('products.show');
        Route::get('products/{product}/options', [$config, 'options'])->name('options');
        Route::get('plans/{plan}', [$catalog, 'plan'])->name('plans.show');
        Route::get('addons', [$config, 'addons'])->name('addons');
        Route::get('attributes', [$config, 'attributes'])->name('attributes');
        Route::get('cycles', [$pricing, 'cycles'])->name('cycles');
        Route::get('regions', [$pricing, 'regions'])->name('regions');
        Route::get('tax-rules', [$pricing, 'taxRules'])->name('tax');
        Route::get('promotions', [$pricing, 'promotions'])->name('promotions');
        Route::get('contract-prices', [$pricing, 'overrides'])->name('overrides');
        Route::get('capacity', [$capacity, 'index'])->name('capacity');
        Route::post('quote-preview', [$catalog, 'previewQuote'])->name('quote-preview');
    });

    Route::middleware('permission:catalog.manage')->group(function () use ($catalog, $config) {
        Route::post('groups', [$catalog, 'saveGroup'])->name('groups.store');
        Route::put('groups/{group}', [$catalog, 'saveGroup'])->name('groups.update');
        Route::delete('groups/{group}', [$catalog, 'deleteGroup'])->name('groups.destroy');
        Route::post('products', [$catalog, 'saveProduct'])->name('products.store');
        Route::put('products/{product}', [$catalog, 'saveProduct'])->name('products.update');
        Route::post('plans', [$catalog, 'savePlan'])->name('plans.store');
        Route::put('plans/{plan}', [$catalog, 'savePlan'])->name('plans.update');
        Route::put('plans/{plan}/attributes', [$catalog, 'saveAttributes'])->name('plans.attributes');
        Route::post('options', [$config, 'saveOption'])->name('options.store');
        Route::put('options/{option}', [$config, 'saveOption'])->name('options.update');
        Route::delete('options/{option}', [$config, 'deleteOption'])->name('options.destroy');
        Route::post('addons', [$config, 'saveAddon'])->name('addons.store');
        Route::put('addons/{addon}', [$config, 'saveAddon'])->name('addons.update');
        Route::delete('addons/{addon}', [$config, 'deleteAddon'])->name('addons.destroy');
        Route::post('attributes', [$config, 'saveAttribute'])->name('attributes.store');
        Route::put('attributes/{attribute}', [$config, 'saveAttribute'])->name('attributes.update');
        Route::delete('attributes/{attribute}', [$config, 'deleteAttribute'])->name('attributes.destroy');
    });

    Route::middleware('permission:pricing.manage')->group(function () use ($catalog, $pricing) {
        Route::post('plans/{plan}/prices', [$catalog, 'setPrice'])->name('plans.prices.store');
        Route::delete('plans/{plan}/prices/{price}', [$catalog, 'deletePrice'])->name('plans.prices.destroy');
        Route::post('plans/{plan}/prices/{price}/end', [$catalog, 'endPrice'])->name('plans.prices.end');
        Route::put('cycles/{cycle}', [$pricing, 'saveCycle'])->name('cycles.update');
        Route::post('regions', [$pricing, 'saveRegion'])->name('regions.store');
        Route::put('regions/{region}', [$pricing, 'saveRegion'])->name('regions.update');
        Route::delete('regions/{region}', [$pricing, 'deleteRegion'])->name('regions.destroy');
        Route::post('tax-rules', [$pricing, 'saveTaxRule'])->name('tax.store');
        Route::put('tax-rules/{rule}', [$pricing, 'saveTaxRule'])->name('tax.update');
        Route::delete('tax-rules/{rule}', [$pricing, 'deleteTaxRule'])->name('tax.destroy');
        Route::post('promotions', [$pricing, 'savePromotion'])->name('promotions.store');
        Route::put('promotions/{promotion}', [$pricing, 'savePromotion'])->name('promotions.update');
        Route::delete('promotions/{promotion}', [$pricing, 'deletePromotion'])->name('promotions.destroy');
        Route::post('contract-prices', [$pricing, 'saveOverride'])->name('overrides.store');
        Route::put('contract-prices/{override}', [$pricing, 'saveOverride'])->name('overrides.update');
        Route::delete('contract-prices/{override}', [$pricing, 'deleteOverride'])->name('overrides.destroy');
    });

    Route::middleware('permission:capacity.manage')->group(function () use ($catalog, $capacity) {
        Route::put('plans/{plan}/locations', [$catalog, 'saveLocations'])->name('plans.locations');
        Route::put('plans/{plan}/requirements', [$catalog, 'saveRequirements'])->name('plans.requirements');
        Route::post('capacity', [$capacity, 'save'])->name('capacity.store');
        Route::put('capacity/{pool}', [$capacity, 'save'])->name('capacity.update');
        Route::delete('capacity/{pool}', [$capacity, 'delete'])->name('capacity.destroy');
    });

    Route::middleware('permission:quotes.manage')->group(function () use ($quotes) {
        Route::get('quote-requests', [$quotes, 'index'])->name('quotes');
        Route::get('quote-requests/{quote}', [$quotes, 'show'])->name('quotes.show');
        Route::patch('quote-requests/{quote}', [$quotes, 'update'])->name('quotes.update');
        Route::post('quote-requests/{quote}/respond', [$quotes, 'respond'])->name('quotes.respond');
    });
});

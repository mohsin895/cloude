<?php

declare(strict_types=1);

use Database\Seeders\DemoContentSeeder;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

beforeEach(function () {
    $this->seed(DemoContentSeeder::class);
    RateLimiter::for('auth', fn () => Limit::none());
    RateLimiter::for('pricing', fn () => Limit::none());
});

function adminHeaders(string $role): array
{
    app('auth')->forgetGuards();

    return test()->bearer(test()->staffToken(test()->staff($role)));
}

it('enforces catalog permissions per staff role and refuses customers', function () {
    $content = adminHeaders('content');      // catalog.view only
    $this->getJson(api('staff/catalog/overview'), $content)->assertOk();
    $this->getJson(api('staff/catalog/products'), $content)->assertOk();
    $this->postJson(api('staff/catalog/groups'), ['slug' => 'x', 'name' => 'X', 'visible' => true], $content)->assertForbidden();
    $this->postJson(api('staff/catalog/promotions'), [], $content)->assertForbidden();
    $this->getJson(api('staff/catalog/quote-requests'), $content)->assertForbidden();

    $support = adminHeaders('support');      // no catalog permissions
    $this->getJson(api('staff/catalog/products'), $support)->assertForbidden();

    [$user] = $this->owner();
    $this->app['auth']->forgetGuards();
    $this->getJson(api('staff/catalog/products'), $this->bearer($this->signIn($user)))->assertForbidden();
    $this->app['auth']->forgetGuards();
    $this->getJson(api('staff/catalog/products'))->assertUnauthorized();
});

it('builds a new product end to end and it appears in the public catalog and the engine', function () {
    $h = adminHeaders('product-manager');
    $group = $this->postJson(api('staff/catalog/groups'), ['slug' => 'ai', 'name' => 'AI infrastructure', 'visible' => true], $h)->assertCreated()->json('data.id');
    $product = $this->postJson(api('staff/catalog/products'), [
        'product_group_id' => $group, 'slug' => 'inference', 'name' => 'Inference servers', 'summary' => 'GPU servers for model inference.', 'kind' => 'server', 'attribute_set' => 'gpu', 'status' => 'active',
        'visibility' => 'public', 'requires_domain' => false, 'requires_location' => true, 'quote_only' => false, 'tax_class' => 'standard',
    ], $h)->assertCreated()->json('data.id');
    $plan = $this->postJson(api('staff/catalog/plans'), ['product_id' => $product, 'slug' => 'inf-1', 'name' => 'Inference 1', 'featured' => true,
        'availability' => 'available', 'status' => 'active', 'visibility' => 'public', 'features' => ['Root access']], $h)->assertCreated()->json('data.id');

    $bad = $this->putJson(api("staff/catalog/plans/{$plan}/attributes"), ['values' => [
        ['key' => 'gpu_count', 'value' => 'two'],
    ]], $h)->assertStatus(422);
    expect($bad->json('errors')['values.0.value'][0])->toBe('GPUs must be a whole number.');
    $this->putJson(api("staff/catalog/plans/{$plan}/attributes"), ['values' => [
        ['key' => 'gpu_model', 'value' => 'L4'], ['key' => 'gpu_count', 'value' => '1'], ['key' => 'vram', 'value' => '24'],
        ['key' => 'billing_unit', 'value' => 'Hourly'], ['key' => 'network', 'value' => '10'],
    ]], $h)->assertOk();
    $this->putJson(api("staff/catalog/plans/{$plan}/attributes"), ['values' => [['key' => 'billing_unit', 'value' => 'Weekly']]], $h)->assertStatus(422);

    $fra = DB::table('locations')->where('code', 'fra')->value('id');
    $this->putJson(api("staff/catalog/plans/{$plan}/locations"), ['locations' => [['location_id' => $fra, 'status' => 'available']]], $h)->assertOk();
    $this->postJson(api("staff/catalog/plans/{$plan}/prices"), ['cycle' => 'hourly', 'currency' => 'USD', 'amount' => '0.9500', 'setup_fee' => '0'], $h)->assertCreated();
    $this->postJson(api("staff/catalog/plans/{$plan}/prices"), ['cycle' => 'monthly', 'currency' => 'USD', 'amount' => '599', 'setup_fee' => '49'], $h)->assertCreated();

    $public = $this->getJson(api('public/products/inference'))->assertOk()->json('data');
    expect($public['plans'][0]['attributes'][0])->toMatchArray(['key' => 'gpu_model', 'value' => 'L4'])
        ->and(collect($public['plans'][0]['prices'])->pluck('cycle')->all())->toBe(['hourly', 'monthly'])
        ->and($public['plans'][0]['locations'][0]['capacity'])->toBe('not_tracked');
    expect(collect($this->getJson(api('public/categories'))->json('data'))->pluck('slug'))->toContain('inference');

    $q = $this->postJson(api('public/pricing/quote'), ['product' => 'inference', 'plan' => 'inf-1', 'cycle' => 'monthly', 'currency' => 'USD', 'location' => 'fra'])->json('data');
    expect($q['orderable'])->toBeTrue()->and($q['totals']['due_today_minor'])->toBe(64800);

    // Capacity: a pool is recorded with explicit confirmation, then the plan sells out.
    $this->putJson(api("staff/catalog/plans/{$plan}/requirements"), ['requirements' => [['resource' => 'gpu:l4', 'units' => 1]]], $h)->assertOk();
    $this->postJson(api('staff/catalog/capacity'), ['location_id' => $fra, 'resource' => 'gpu:l4', 'label' => 'L4 cards', 'total_units' => 2, 'reserved_units' => 0], $h)
        ->assertStatus(422)->assertJsonPath('errors.confirm.0', 'Confirm that these figures come from your inventory or the provider.');
    $pool = $this->postJson(api('staff/catalog/capacity'), ['location_id' => $fra, 'resource' => 'gpu:l4', 'label' => 'L4 cards', 'total_units' => 2, 'reserved_units' => 0, 'confirm' => true], $h)
        ->assertCreated()->json('data.id');
    expect($this->postJson(api('public/pricing/quote'), ['product' => 'inference', 'plan' => 'inf-1', 'cycle' => 'monthly', 'currency' => 'USD', 'location' => 'fra', 'quantity' => 3])
        ->json('data.issues.0.code'))->toBe('capacity.insufficient');
    $pools = collect($this->getJson(api('staff/catalog/capacity'), $h)->assertOk()->json('data'));
    expect($pools->firstWhere('id', $pool))->toMatchArray(['used' => 0, 'free' => 2, 'stale' => false, 'source' => 'manual']);

    expect(DB::table('audit_logs')->whereIn('event', ['product.created', 'plan.created', 'plan_price.created', 'capacity_pool.created', 'plan_attribute_value.created'])->count())->toBeGreaterThanOrEqual(5);
});

it('keeps price history: new prices close the old ones, past prices are never edited', function () {
    $h = adminHeaders('product-manager');
    $plan = DB::table('plans as pl')->join('products as p', 'p.id', '=', 'pl.product_id')->where(['p.slug' => 'vps', 'pl.slug' => 'vps-1'])->value('pl.id');
    $current = DB::table('plan_prices')->where(['plan_id' => $plan, 'cycle' => 'monthly', 'currency' => 'USD'])->whereNull('effective_to')->first();

    $this->postJson(api("staff/catalog/plans/{$plan}/prices"), ['cycle' => 'monthly', 'currency' => 'USD', 'amount' => '5.49', 'effective_from' => now()->subDay()->toIso8601String()], $h)
        ->assertStatus(422)->assertJsonPath('code', 'pricing.backdated');
    $this->postJson(api("staff/catalog/plans/{$plan}/prices"), ['cycle' => 'monthly', 'currency' => 'USD', 'amount' => '5.49'], $h)->assertCreated();
    expect(DB::table('plan_prices')->where('id', $current->id)->value('effective_to'))->not->toBeNull()
        ->and(DB::table('plan_prices')->where('id', $current->id)->value('amount'))->toBe($current->amount);
    $started = DB::table('plan_prices')->where(['plan_id' => $plan, 'cycle' => 'monthly', 'currency' => 'USD'])->whereNull('effective_to')->value('id');
    $this->deleteJson(api("staff/catalog/plans/{$plan}/prices/{$started}"), [], $h)->assertStatus(409)->assertJsonPath('code', 'pricing.price_started');

    // A promotional window must be below the regular price and must not overlap another window.
    $this->postJson(api("staff/catalog/plans/{$plan}/prices"), ['cycle' => 'monthly', 'currency' => 'USD', 'amount' => '6', 'regular_amount' => '5.49', 'effective_to' => now()->addWeek()->toIso8601String()], $h)->assertStatus(422);
    $promo = $this->postJson(api("staff/catalog/plans/{$plan}/prices"), ['cycle' => 'monthly', 'currency' => 'USD', 'amount' => '3.99', 'regular_amount' => '5.49', 'label' => 'Spring', 'effective_to' => now()->addWeek()->toIso8601String()], $h)
        ->assertCreated()->assertJsonPath('data.promotional', true)->json('data.id');
    $this->postJson(api("staff/catalog/plans/{$plan}/prices"), ['cycle' => 'monthly', 'currency' => 'USD', 'amount' => '2.99', 'regular_amount' => '5.49', 'effective_from' => now()->addDay()->toIso8601String(), 'effective_to' => now()->addDays(3)->toIso8601String()], $h)
        ->assertStatus(409)->assertJsonPath('code', 'pricing.window_overlap');
    expect($this->postJson(api('public/pricing/quote'), ['plan_id' => $plan, 'cycle' => 'monthly', 'currency' => 'USD', 'location' => 'sin'])->json('data.lines.0.recurring_minor'))->toBe(399);
    $this->travel(2)->seconds();
    $this->postJson(api("staff/catalog/plans/{$plan}/prices/{$promo}/end"), [], $h)->assertOk();
    $this->travel(1)->seconds();
    expect($this->postJson(api('public/pricing/quote'), ['plan_id' => $plan, 'cycle' => 'monthly', 'currency' => 'USD', 'location' => 'sin'])->json('data.lines.0.recurring_minor'))->toBe(549);

    // Content editors cannot change prices.
    $this->postJson(api("staff/catalog/plans/{$plan}/prices"), ['cycle' => 'monthly', 'currency' => 'USD', 'amount' => '1'], adminHeaders('content'))->assertForbidden();
});

it('manages options, add-ons, promotions, regions, tax rules and contract prices with validation', function () {
    $h = adminHeaders('product-manager');
    $vps = DB::table('products')->where('slug', 'vps')->value('id');

    $this->postJson(api('staff/catalog/options'), ['product_id' => $vps, 'key' => 'snapshots', 'label' => 'Snapshots', 'type' => 'quantity', 'required' => false, 'active' => true,
        'min_quantity' => 0, 'max_quantity' => 10, 'values' => [['value' => 'a', 'label' => 'A'], ['value' => 'b', 'label' => 'B']]], $h)->assertStatus(422);
    $opt = $this->postJson(api('staff/catalog/options'), ['product_id' => $vps, 'key' => 'snapshots', 'label' => 'Snapshots', 'type' => 'quantity', 'required' => false, 'active' => true,
        'min_quantity' => 0, 'max_quantity' => 10, 'unit' => 'slots', 'values' => [['value' => 'slot', 'label' => 'Snapshot slot', 'prices' => [['cycle' => 'monthly', 'currency' => 'USD', 'amount' => '1.50']]]]], $h)
        ->assertCreated()->json('data.id');
    $q = $this->postJson(api('public/pricing/quote'), ['product' => 'vps', 'plan' => 'vps-1', 'cycle' => 'monthly', 'currency' => 'USD', 'location' => 'sin', 'options' => ['snapshots' => 3]])->json('data');
    expect(collect($q['lines'])->firstWhere('key', 'snapshots')['recurring_minor'])->toBe(450);
    // Priced for monthly USD only: other combinations are refused rather than given away free.
    expect($this->postJson(api('public/pricing/quote'), ['product' => 'vps', 'plan' => 'vps-1', 'cycle' => 'annual', 'currency' => 'USD', 'location' => 'sin', 'options' => ['snapshots' => 3]])->json('data.issues.0.code'))->toBe('option.price_missing');
    $this->deleteJson(api("staff/catalog/options/{$opt}"), [], $h)->assertNoContent();

    $this->postJson(api('staff/catalog/addons'), ['slug' => 'setup-help', 'name' => 'Setup help', 'billing' => 'one_time', 'status' => 'active', 'visibility' => 'public', 'max_quantity' => 1, 'tax_class' => 'standard',
        'product_ids' => [$vps], 'prices' => [['cycle' => 'monthly', 'currency' => 'USD', 'amount' => '20']]], $h)->assertStatus(422);
    $this->postJson(api('staff/catalog/addons'), ['slug' => 'setup-help', 'name' => 'Setup help', 'billing' => 'one_time', 'status' => 'active', 'visibility' => 'public', 'max_quantity' => 1, 'tax_class' => 'standard',
        'product_ids' => [$vps], 'prices' => [['cycle' => null, 'currency' => 'USD', 'amount' => '20']]], $h)->assertCreated();
    expect(collect($this->getJson(api('public/products/vps'))->json('data.addons'))->pluck('slug')->all())->toContain('setup-help');

    $this->postJson(api('staff/catalog/promotions'), ['kind' => 'automatic', 'code' => 'NOPE', 'name' => 'Bad', 'type' => 'percent', 'value' => 10, 'applies_to_setup' => false, 'first_cycle_only' => true, 'new_customers_only' => false, 'stackable' => false, 'active' => true], $h)->assertStatus(422);
    $this->postJson(api('staff/catalog/promotions'), ['kind' => 'code', 'code' => 'BIG', 'name' => 'Too big', 'type' => 'percent', 'value' => 150, 'applies_to_setup' => false, 'first_cycle_only' => true, 'new_customers_only' => false, 'stackable' => false, 'active' => true], $h)->assertStatus(422);
    $this->postJson(api('staff/catalog/promotions'), ['kind' => 'code', 'code' => 'FIX5', 'name' => 'Five off', 'type' => 'fixed', 'value' => 5, 'applies_to_setup' => false, 'first_cycle_only' => true, 'new_customers_only' => false, 'stackable' => false, 'active' => true], $h)
        ->assertStatus(422)->assertJsonValidationErrors(['currency']);
    $this->postJson(api('staff/catalog/promotions'), ['kind' => 'code', 'code' => 'FIX5', 'name' => 'Five off', 'type' => 'fixed', 'value' => 5, 'currency' => 'USD', 'applies_to' => ['products' => [$vps], 'cycles' => ['monthly']],
        'applies_to_setup' => false, 'first_cycle_only' => true, 'new_customers_only' => false, 'stackable' => false, 'active' => true], $h)->assertCreated();
    expect($this->postJson(api('public/pricing/quote'), ['product' => 'vps', 'plan' => 'vps-2', 'cycle' => 'monthly', 'currency' => 'USD', 'location' => 'sin', 'promo_code' => 'fix5'])->json('data.discounts.0.amount_minor'))->toBe(500);
    $used = DB::table('coupons')->where('code', 'WELCOME10')->value('id');
    $this->deleteJson(api("staff/catalog/promotions/{$used}"), [], $h)->assertNoContent(); // never redeemed, so it can go

    $this->postJson(api('staff/catalog/regions'), ['code' => 'bd-2', 'name' => 'Duplicate BD', 'country_codes' => ['BD'], 'default_currency' => 'BDT', 'active' => true], $h)
        ->assertStatus(409)->assertJsonPath('code', 'pricing.region_overlap');
    $this->postJson(api('staff/catalog/tax-rules'), ['country_code' => 'IN', 'name' => 'GST (test)', 'rate_percent' => 18, 'inclusive' => false, 'effective_from' => '2025-01-01', 'active' => true], $h)->assertCreated();
    $q = $this->postJson(api('public/pricing/quote'), ['product' => 'vps', 'plan' => 'vps-2', 'cycle' => 'monthly', 'currency' => 'USD', 'location' => 'sin', 'country' => 'IN'])->json('data');
    expect($q['taxes'][0])->toMatchArray(['name' => 'GST (test)', 'rate_percent' => '18']);

    $this->putJson(api('staff/catalog/cycles/monthly'), ['label' => 'Month to month', 'active' => true, 'sort' => 1], $h)->assertOk();
    expect(collect($this->getJson(api('public/products/vps'))->json('data.cycles'))->firstWhere('code', 'monthly')['label'])->toBe('Month to month');

    [, $org] = $this->owner();
    $plan = DB::table('plans')->where('slug', 'vps-2')->value('id');
    $this->postJson(api('staff/catalog/contract-prices'), ['organization_id' => $org->id, 'plan_id' => $plan, 'cycle' => 'monthly', 'currency' => 'USD', 'amount' => '9', 'starts_at' => now()->toIso8601String()], $h)->assertCreated();
    $this->postJson(api('staff/catalog/contract-prices'), ['organization_id' => $org->id, 'plan_id' => $plan, 'cycle' => 'monthly', 'currency' => 'USD', 'amount' => '8', 'starts_at' => now()->addDay()->toIso8601String()], $h)
        ->assertStatus(409)->assertJsonPath('code', 'pricing.override_overlap');
    $preview = $this->postJson(api('staff/catalog/quote-preview'), ['plan_id' => $plan, 'cycle' => 'monthly', 'currency' => 'USD', 'location' => 'sin', 'organization_id' => $org->id], $h)->assertOk()->json('data');
    expect($preview['contract_price'])->toBeTrue()->and($preview['lines'][0]['recurring_minor'])->toBe(900);
});

it('reports catalog health on the overview', function () {
    $h = adminHeaders('product-manager');
    $plan = DB::table('plans as pl')->join('products as p', 'p.id', '=', 'pl.product_id')->where(['p.slug' => 'cdn', 'pl.slug' => 'cdn-start'])->value('pl.id');
    DB::table('plan_prices')->where('plan_id', $plan)->update(['effective_to' => now()->subMinute()]);
    $o = $this->getJson(api('staff/catalog/overview'), $h)->assertOk()->json('data');
    expect(collect($o['missing_prices'])->pluck('id')->all())->toContain($plan)
        ->and($o['active_promotions'])->toBe(3)
        ->and($o['pools_unverified'])->toBe(4); // demo pools were never confirmed by staff
});

it('accepts forms that send optional fields as null (as the admin console does)', function () {
    $h = adminHeaders('product-manager');
    $this->postJson(api('staff/catalog/groups'), ['slug' => 'nulls', 'name' => 'Nulls', 'visible' => true, 'sort' => null, 'summary' => null], $h)->assertCreated()->assertJsonPath('data.sort', 0);
    $this->postJson(api('staff/catalog/promotions'), ['kind' => 'code', 'code' => 'NULLS', 'name' => 'Nulls', 'type' => 'percent', 'value' => '50', 'currency' => null, 'priority' => null,
        'applies_to' => ['products' => [], 'cycles' => [], 'addons' => false], 'applies_to_setup' => false, 'first_cycle_only' => true, 'recurring_cycles' => null, 'min_term_months' => null,
        'countries' => [], 'max_redemptions' => null, 'per_customer_limit' => null, 'new_customers_only' => false, 'stackable' => false, 'starts_at' => null, 'ends_at' => null, 'active' => true], $h)
        ->assertCreated()->assertJsonPath('data.priority', 0)->assertJsonPath('data.applies_to', null);
    $this->postJson(api('staff/catalog/tax-rules'), ['country_code' => 'NP', 'name' => 'VAT', 'rate_percent' => '13', 'inclusive' => false, 'priority' => null, 'tax_class' => null, 'region' => null,
        'effective_from' => '2025-01-01', 'effective_to' => null, 'active' => true], $h)->assertCreated();
});

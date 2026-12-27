<?php

declare(strict_types=1);

use App\Modules\Pricing\Models\Coupon;
use App\Modules\Pricing\Models\OrganizationPriceOverride;
use App\Modules\Pricing\Models\PlanPrice;
use App\Modules\Pricing\Models\TaxRate;
use Database\Seeders\DemoContentSeeder;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->seed(DemoContentSeeder::class);
    RateLimiter::for('auth', fn () => Limit::none());
    RateLimiter::for('pricing', fn () => Limit::none());
});

function planId(string $product, string $plan): string
{
    return (string) DB::table('plans as pl')->join('products as p', 'p.id', '=', 'pl.product_id')->where(['p.slug' => $product, 'pl.slug' => $plan])->value('pl.id');
}

function quote(array $body, array $headers = []): TestResponse
{
    return test()->postJson(api('public/pricing/quote'), $body, $headers);
}

it('prices a configured server: plan, options, add-ons, stacked promotions and VAT', function () {
    $res = quote(['product' => 'vps', 'plan' => 'vps-2', 'cycle' => 'annual', 'currency' => 'BDT', 'location' => 'sin', 'country' => 'BD', 'promo_code' => 'BDT500',
        'options' => ['management' => 'managed', 'extra_ipv4' => 2, 'backups' => true], 'addons' => [['slug' => 'priority-support']]])->assertOk()->json('data');

    expect($res['orderable'])->toBeTrue()->and($res['issues'])->toBe([])
        ->and(collect($res['lines'])->pluck('recurring_minor', 'key')->all())->toBe(['vps-2' => 1479000, 'os' => 0, 'management' => 3600000, 'extra_ipv4' => 840000, 'backups' => 480000, 'priority-support' => 1800000])
        ->and(collect($res['lines'])->firstWhere('key', 'extra_ipv4')['setup_minor'])->toBe(40000);

    // 10% automatic promotion on plan + options (add-ons excluded), then the stackable ৳500 code.
    expect(collect($res['discounts'])->pluck('amount_minor')->all())->toBe([639900, 50000]);
    $t = $res['totals'];
    expect($t['recurring_minor'])->toBe(8199000)
        ->and($t['discount_minor'])->toBe(689900)
        ->and($t['tax_minor'])->toBe(1132365)                    // 15% of 8,199,000 + 40,000 − 689,900
        ->and($t['due_today_minor'])->toBe(8681465)
        ->and($t['renewal_minor'])->toBe(9428850)                // both promotions are first-cycle only
        ->and($t['monthly_equivalent_minor'])->toBe(785738)
        ->and(array_sum(array_column($res['lines'], 'recurring_minor')) + array_sum(array_column($res['lines'], 'setup_minor')) - $t['discount_minor'] + $t['tax_minor'])->toBe($t['due_today_minor']);
});

it('reports why a configuration cannot be ordered, without inventing prices', function () {
    $base = ['product' => 'vps', 'plan' => 'vps-2', 'cycle' => 'monthly', 'currency' => 'USD'];
    $codes = fn (array $body) => array_column(quote($body)->assertOk()->json('data.issues'), 'code');

    expect($codes($base))->toBe(['location.required'])
        ->and($codes($base + ['location' => 'lon']))->toBe(['location.unavailable'])
        ->and($codes($base + ['location' => 'sin', 'options' => ['extra_ipv4' => 9]]))->toBe(['option.invalid'])
        ->and($codes($base + ['location' => 'sin', 'options' => ['os' => 'templeos']]))->toBe(['option.invalid'])
        ->and($codes($base + ['location' => 'sin', 'options' => ['colour' => 'red']]))->toBe(['option.unknown'])
        ->and($codes($base + ['location' => 'sin', 'addons' => [['slug' => 'migration']]]))->toBe(['addon.invalid']) // hosting-only add-on
        ->and($codes(['product' => 'gpu', 'plan' => 'gpu-8x', 'cycle' => 'monthly', 'currency' => 'USD', 'location' => 'fra']))->toContain('plan.quote_only', 'price.missing')
        ->and($codes(['product' => 'vps', 'plan' => 'vps-2', 'cycle' => 'hourly', 'currency' => 'USD', 'location' => 'sin']))->toBe(['price.missing']);

    quote(array_merge($base, ['currency' => 'EUR', 'location' => 'sin']))->assertOk()->assertJsonPath('data.issues.0.code', 'currency.unsupported')->assertJsonPath('data.totals', null);
    quote(['product' => 'vps', 'plan' => 'nope', 'cycle' => 'monthly', 'currency' => 'USD'])->assertNotFound();
});

it('refuses plans that are hidden, retired or sold out and orders beyond recorded capacity', function () {
    $vps2 = planId('vps', 'vps-2');
    DB::table('plans')->where('id', $vps2)->update(['visibility' => 'hidden']);
    expect(array_column(quote(['plan_id' => $vps2, 'cycle' => 'monthly', 'currency' => 'USD', 'location' => 'sin'])->json('data.issues'), 'code'))->toBe(['plan.unavailable']);
    DB::table('plans')->where('id', $vps2)->update(['visibility' => 'unlisted']); // a direct link can still be quoted
    quote(['plan_id' => $vps2, 'cycle' => 'monthly', 'currency' => 'USD', 'location' => 'sin'])->assertJsonPath('data.orderable', true);

    // Singapore pool: 256 vCPU, 16 reserved → 240 free; vps-8 needs 8 vCPU each, so 30 instances fit.
    $vps8 = planId('vps', 'vps-8');
    quote(['plan_id' => $vps8, 'cycle' => 'monthly', 'currency' => 'USD', 'location' => 'sin', 'quantity' => 20])->assertJsonPath('data.orderable', true);
    $sin = DB::table('locations')->where('code', 'sin')->value('id');
    DB::table('capacity_pools')->where(['location_id' => $sin, 'resource' => 'vcpu'])->update(['total_units' => 40]);
    $res = quote(['plan_id' => $vps8, 'cycle' => 'monthly', 'currency' => 'USD', 'location' => 'sin', 'quantity' => 4])->json('data');
    expect($res['orderable'])->toBeFalse()->and($res['issues'][0]['code'])->toBe('capacity.insufficient')->and($res['issues'][0]['message'])->toContain('Only 3');

    // Live services hold capacity: 3 active vps-8 in Singapore leave nothing.
    [, $org] = $this->owner();
    $plan = DB::table('plans')->where('id', $vps8)->first();
    foreach (range(1, 3) as $i) {
        DB::table('services')->insert(['id' => strtolower((string) Str::ulid()), 'organization_id' => $org->id, 'product_id' => $plan->product_id, 'plan_id' => $vps8,
            'provider_account_id' => DB::table('provider_accounts')->value('id'), 'location_id' => $sin, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    }
    expect(quote(['plan_id' => $vps8, 'cycle' => 'monthly', 'currency' => 'USD', 'location' => 'sin'])->json('data.issues.0.code'))->toBe('capacity.insufficient');
    $this->getJson(api('public/products/vps'))->assertOk()->assertJsonPath('data.plans.3.locations.0.status', 'sold_out');

    // A location with no recorded pool is never shown as having stock: it is "unverified".
    $nyc = quote(['plan_id' => $vps8, 'cycle' => 'monthly', 'currency' => 'USD', 'location' => 'nyc'])->json('data');
    expect($nyc['orderable'])->toBeTrue()->and($nyc['warnings'])->toContain('Our team confirms capacity in New York before provisioning.');
    expect(collect($this->getJson(api('public/products/vps'))->json('data.plans.3.locations'))->firstWhere('code', 'nyc'))
        ->toMatchArray(['capacity' => 'unverified', 'free_instances' => null, 'status' => 'available']);

    DB::table('plan_locations')->where(['plan_id' => $vps8])->where('location_id', DB::table('locations')->where('code', 'fra')->value('id'))->update(['status' => 'sold_out']);
    expect(quote(['plan_id' => $vps8, 'cycle' => 'monthly', 'currency' => 'USD', 'location' => 'fra'])->json('data.issues.0.code'))->toBe('location.sold_out');
});

it('uses regional prices for the buyer’s country and falls back to global prices', function () {
    $id = planId('shared-hosting', 'starter');
    $global = quote(['plan_id' => $id, 'cycle' => 'annual', 'currency' => 'BDT', 'location' => 'sin'])->json('data.lines.0.recurring_minor');
    $region = DB::table('pricing_regions')->where('code', 'bd')->value('id');
    PlanPrice::query()->create(['plan_id' => $id, 'pricing_region_id' => $region, 'cycle' => 'annual', 'currency' => 'BDT', 'amount' => '999', 'setup_fee' => '0', 'effective_from' => now()->subMinute()]);

    $bd = quote(['plan_id' => $id, 'cycle' => 'annual', 'currency' => 'BDT', 'location' => 'sin', 'country' => 'BD'])->json('data');
    expect($bd['lines'][0]['recurring_minor'])->toBe(99900)->and($bd['pricing_region']['code'])->toBe('bd');
    expect(quote(['plan_id' => $id, 'cycle' => 'annual', 'currency' => 'BDT', 'location' => 'sin', 'country' => 'IN'])->json('data.lines.0.recurring_minor'))->toBe($global);
    // The website keeps showing global prices.
    expect(collect($this->getJson(api('public/categories/shared-hosting/plans'))->json('data.plans.0.prices'))->firstWhere(fn ($p) => $p['cycle'] === 'annual' && $p['currency'] === 'BDT')['amount_minor'])->toBe($global);
});

it('applies a promotional price window and returns to the regular price when it ends', function () {
    $id = planId('vps', 'vps-1');
    PlanPrice::query()->create(['plan_id' => $id, 'cycle' => 'monthly', 'currency' => 'USD', 'amount' => '4.00', 'regular_amount' => '6.99', 'setup_fee' => '0',
        'label' => 'Launch offer', 'effective_from' => now()->subMinute(), 'effective_to' => now()->addDay()]);
    $line = quote(['plan_id' => $id, 'cycle' => 'monthly', 'currency' => 'USD', 'location' => 'sin'])->json('data.lines.0');
    expect($line)->toMatchArray(['recurring_minor' => 400, 'regular_minor' => 699, 'note' => 'Launch offer']);

    $this->travel(2)->days();
    $line = quote(['plan_id' => $id, 'cycle' => 'monthly', 'currency' => 'USD', 'location' => 'sin'])->json('data.lines.0');
    expect($line['regular_minor'])->toBeNull()->and($line['recurring_minor'])->not->toBe(400);
});

it('chooses the best exclusive promotion and explains codes that do not apply', function () {
    $base = ['product' => 'vps', 'plan' => 'vps-2', 'currency' => 'BDT', 'location' => 'sin'];

    // Annual: the automatic 10% and WELCOME10 (also 10%, exclusive) → only one applies.
    $res = quote($base + ['cycle' => 'annual', 'promo_code' => 'welcome10'])->json('data');
    expect($res['discounts'])->toHaveCount(1)->and($res['warnings'])->toContain('Your code was not applied because a better promotion already applies. Promotions of this kind do not combine.');

    // Monthly: the automatic one needs annual billing, so the code applies (codes are case-insensitive).
    $res = quote($base + ['cycle' => 'monthly', 'promo_code' => 'welcome10'])->json('data');
    expect($res['discounts'][0]['code'])->toBe('WELCOME10')->and($res['discounts'][0]['amount_minor'])->toBe(14500);

    expect(quote($base + ['cycle' => 'monthly', 'promo_code' => 'NOPE'])->json('data.issues.0.code'))->toBe('promo.not_found');
    Coupon::query()->create(['kind' => 'code', 'code' => 'LATER', 'name' => 'Later', 'type' => 'percent', 'value' => '5', 'starts_at' => now()->addDay(), 'first_cycle_only' => true, 'active' => true]);
    Coupon::query()->create(['kind' => 'code', 'code' => 'GONE', 'name' => 'Gone', 'type' => 'percent', 'value' => '5', 'max_redemptions' => 1, 'first_cycle_only' => true, 'active' => true]);
    [$buyer, $buyerOrg] = $this->owner();
    $orderId = strtolower((string) Str::ulid());
    DB::table('orders')->insert(['id' => $orderId, 'number' => 'O-TEST-1', 'organization_id' => $buyerOrg->id, 'placed_by' => $buyer->id, 'currency' => 'BDT',
        'subtotal' => '100', 'total' => '100', 'idempotency_key' => 'test-'.$orderId, 'contact' => '{}', 'billing_address' => '{}', 'terms_version' => '1', 'terms_accepted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    DB::table('coupon_redemptions')->insert(['id' => strtolower((string) Str::ulid()), 'coupon_id' => Coupon::query()->where('code', 'GONE')->value('id'),
        'order_id' => $orderId, 'organization_id' => $buyerOrg->id, 'currency' => 'BDT', 'amount' => '1', 'created_at' => now(), 'updated_at' => now()]);
    Coupon::query()->create(['kind' => 'code', 'code' => 'LONG', 'name' => 'Long term', 'type' => 'percent', 'value' => '20', 'min_term_months' => 12, 'first_cycle_only' => false, 'active' => true]);
    Coupon::query()->create(['kind' => 'code', 'code' => 'INDIA', 'name' => 'India', 'type' => 'percent', 'value' => '20', 'countries' => ['IN'], 'first_cycle_only' => true, 'active' => true]);

    $msg = fn (string $code, array $extra = []) => quote($base + ['cycle' => 'monthly', 'promo_code' => $code] + $extra)->json('data.issues.0.message');
    expect($msg('LATER'))->toBe('Later has not started yet.')
        ->and($msg('GONE'))->toBe('Gone has been fully redeemed.')
        ->and($msg('LONG'))->toBe('Long term needs a billing period of at least 12 months.')
        ->and($msg('INDIA', ['country' => 'BD']))->toBe('India is not available in your country.')
        ->and($msg('INDIA'))->toBe('India depends on your billing country. Choose it to see the discount.');

    // A recurring 20% beats the automatic 10% (only one exclusive promotion applies) and also lowers renewals.
    $res = quote($base + ['cycle' => 'annual', 'promo_code' => 'LONG'])->json('data');
    expect($res['discounts'])->toHaveCount(1)->and($res['discounts'][0]['code'])->toBe('LONG')->and($res['discounts'][0]['duration'])->toBe('forever')
        ->and($res['totals']['renewal_minor'])->toBeLessThan($res['totals']['recurring_minor'])->and($res['totals']['renewal_minor'])->toBe($res['totals']['recurring_minor'] - $res['discounts'][0]['renewal_amount_minor']);
});

it('checks per-customer rules and contract prices for a signed-in organisation', function () {
    [$user, $org] = $this->owner();
    $h = $this->bearer($this->signIn($user));
    $base = ['product' => 'vps', 'plan' => 'vps-2', 'cycle' => 'monthly', 'currency' => 'BDT', 'location' => 'sin', 'promo_code' => 'WELCOME10'];

    expect(quote($base + ['organization_id' => $org->id], $h)->json('data.discounts.0.code'))->toBe('WELCOME10');
    // Not a new customer any more.
    DB::table('services')->insert(['id' => strtolower((string) Str::ulid()), 'organization_id' => $org->id, 'product_id' => DB::table('products')->where('slug', 'vps')->value('id'),
        'plan_id' => planId('vps', 'vps-1'), 'provider_account_id' => DB::table('provider_accounts')->value('id'), 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    expect(quote($base + ['organization_id' => $org->id], $h)->json('data.issues.0.message'))->toBe('Welcome offer (demo) is for new customers only.');

    // Contract price replaces the list price and promotions do not stack on it.
    OrganizationPriceOverride::query()->create(['organization_id' => $org->id, 'plan_id' => planId('vps', 'vps-2'), 'cycle' => 'monthly', 'currency' => 'BDT', 'amount' => '1000', 'setup_fee' => '0', 'starts_at' => now()->subDay()]);
    $res = quote(array_diff_key($base, ['promo_code' => 1]) + ['organization_id' => $org->id], $h)->json('data');
    expect($res['contract_price'])->toBeTrue()->and($res['lines'][0])->toMatchArray(['recurring_minor' => 100000, 'note' => 'Contract price']);

    // Someone else cannot borrow the organisation's contract price, signed in or not.
    [$other] = $this->owner();
    $this->app['auth']->forgetGuards();
    expect(quote(array_diff_key($base, ['promo_code' => 1]) + ['organization_id' => $org->id], $this->bearer($this->signIn($other)))->json('data.contract_price'))->toBeFalse();
    $this->app['auth']->forgetGuards();
    expect(quote(array_diff_key($base, ['promo_code' => 1]) + ['organization_id' => $org->id])->json('data.contract_price'))->toBeFalse();
});

it('handles tax-inclusive rules, tax classes, hourly billing and quantity', function () {
    TaxRate::query()->where('country_code', 'BD')->update(['inclusive' => true]);
    $res = quote(['product' => 'vps', 'plan' => 'vps-2', 'cycle' => 'monthly', 'currency' => 'BDT', 'location' => 'sin', 'country' => 'BD', 'quantity' => 2])->json('data');
    expect($res['lines'][0]['recurring_minor'])->toBe(290000)
        ->and($res['totals']['tax_inclusive'])->toBeTrue()
        ->and($res['totals']['tax_minor'])->toBe(37826)          // 2,900 × 15/115 = 378.26
        ->and($res['totals']['due_today_minor'])->toBe(290000);  // already included

    // A zero-rated tax class for server products.
    TaxRate::query()->create(['country_code' => 'BD', 'name' => 'Zero-rated (test)', 'rate_percent' => '0', 'inclusive' => false, 'tax_class' => 'export', 'effective_from' => '2024-01-01', 'active' => true, 'priority' => 5]);
    DB::table('products')->where('slug', 'vps')->update(['tax_class' => 'export']);
    $res = quote(['product' => 'vps', 'plan' => 'vps-2', 'cycle' => 'monthly', 'currency' => 'BDT', 'location' => 'sin', 'country' => 'BD'])->json('data');
    expect($res['taxes'])->toBe([])->and($res['warnings'])->toContain('No tax applies to this order for the selected country, according to our current tax rules.');

    $id = planId('gpu', 'gpu-1x');
    PlanPrice::query()->create(['plan_id' => $id, 'cycle' => 'hourly', 'currency' => 'USD', 'amount' => '1.2500', 'setup_fee' => '10', 'effective_from' => now()->subMinute()]);
    $res = quote(['plan_id' => $id, 'cycle' => 'hourly', 'currency' => 'USD', 'location' => 'fra'])->json('data');
    expect($res['billing_unit'])->toBe('hour')->and($res['totals']['due_today_minor'])->toBe(1000)->and($res['totals']['monthly_equivalent_minor'])->toBeNull();
});

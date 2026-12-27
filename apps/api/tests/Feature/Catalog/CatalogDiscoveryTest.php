<?php

declare(strict_types=1);

use App\Modules\Catalog\Notifications\QuoteReady;
use Database\Seeders\DemoContentSeeder;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;

beforeEach(function () {
    $this->seed(DemoContentSeeder::class);
    RateLimiter::for('catalog', fn () => Limit::none());
    RateLimiter::for('auth', fn () => Limit::none());
});

it('serves a configurable product with attributes, options, add-ons, availability and promotions', function () {
    $d = $this->getJson(api('public/products/vps'))->assertOk()->json('data');

    expect($d['product'])->toMatchArray(['slug' => 'vps', 'attribute_set' => 'server', 'requires_location' => true])
        ->and(collect($d['attributes'])->pluck('key')->all())->toContain('vcpu', 'ram', 'storage', 'bandwidth', 'ipv4', 'os', 'virtualization', 'management')
        ->and(collect($d['plans'][1]['attributes'])->pluck('value', 'key')->only(['vcpu', 'ram', 'storage'])->all())->toBe(['vcpu' => '2', 'ram' => '4 GB', 'storage' => '80 GB'])
        ->and(collect($d['options'])->pluck('type', 'key')->all())->toBe(['os' => 'select', 'management' => 'select', 'extra_ipv4' => 'quantity', 'backups' => 'boolean'])
        ->and($d['options'][0]['values'][0])->toMatchArray(['value' => 'ubuntu-24-04', 'is_default' => true, 'included' => true])
        ->and(collect($d['addons'])->pluck('slug')->all())->toBe(['priority-support'])
        ->and($d['promotions'][0]['name'])->toBe('Annual server saving (demo)')
        ->and(collect($d['countries'])->pluck('code')->all())->toContain('BD')
        ->and(collect($d['plans'][0]['locations'])->pluck('code')->all())->toBe(['sin', 'fra', 'nyc']);

    // Hidden products and plans never appear; unlisted products open by direct link only.
    DB::table('products')->where('slug', 'vds')->update(['visibility' => 'unlisted']);
    $this->getJson(api('public/products/vds'))->assertOk();
    expect(collect($this->getJson(api('public/categories'))->json('data'))->pluck('slug')->all())->not->toContain('vds');
    DB::table('products')->where('slug', 'vds')->update(['visibility' => 'hidden']);
    $this->getJson(api('public/products/vds'))->assertNotFound()->assertJsonPath('code', 'catalog.product_not_found');
    DB::table('plans')->where('slug', 'vps-8')->update(['visibility' => 'hidden']);
    expect(collect($this->getJson(api('public/products/vps'))->json('data.plans'))->pluck('slug')->all())->not->toContain('vps-8');
    $this->getJson(api('public/products/domain-registration'))->assertNotFound();
});

it('searches plans by text, type, attribute ranges, price and location', function () {
    $search = fn (array $q) => $this->getJson(api('public/catalog/search?'.http_build_query($q)))->assertOk();

    $res = $search(['q' => 'root linux', 'type' => 'server', 'filters' => ['ram' => ['min' => 8]], 'sort' => 'price', 'currency' => 'BDT']);
    $slugs = collect($res->json('data'))->map(fn ($p) => $p['product']['slug'].'/'.$p['slug'])->all();
    expect($slugs[0])->toBe('vps/vps-4')->and($slugs)->not->toContain('vps/vps-2');
    $prices = collect($res->json('data'))->pluck('price.monthly_equivalent_minor')->all();
    expect($prices)->toBe(collect($prices)->sort()->values()->all());
    expect(collect($res->json('meta.facets'))->pluck('key')->all())->toContain('vcpu', 'ram', 'storage');

    expect(collect($search(['q' => 'wordpress'])->json('data'))->pluck('product.slug')->unique()->values()->all())->toContain('wordpress-hosting');
    expect($search(['q' => 'zzzz-nothing'])->json('meta.total'))->toBe(0);
    expect(collect($search(['type' => 'server', 'location' => 'sin'])->json('data'))->pluck('product.slug')->unique()->all())->not->toContain('dedicated-nope');
    $cheap = $search(['type' => 'server', 'max_monthly' => 150000, 'currency' => 'BDT'])->json('data');
    expect(collect($cheap)->every(fn ($p) => $p['price']['monthly_equivalent_minor'] <= 150000))->toBeTrue()->and($cheap)->not->toBeEmpty();
    $this->getJson(api('public/catalog/search?type=spaceship'))->assertStatus(422);
});

it('compares plans row by row and marks the strongest value', function () {
    $ids = DB::table('plans as pl')->join('products as p', 'p.id', '=', 'pl.product_id')->where('p.slug', 'vps')->orderBy('pl.sort')->limit(3)->pluck('pl.id')->all();
    $d = $this->getJson(api('public/catalog/compare?plans='.implode(',', $ids).'&currency=USD'))->assertOk()->json('data');

    expect(collect($d['plans'])->pluck('id')->all())->toBe($ids);
    $ram = collect($d['rows'])->firstWhere('key', 'ram');
    expect($ram['values'])->toBe(['2 GB', '4 GB', '8 GB'])->and($ram['best'])->toBe(2)
        ->and(collect($d['rows'])->firstWhere('key', 'ipv4')['best'])->toBeNull() // all equal
        ->and(collect($d['rows'])->last()['key'])->toBe('locations');
    $this->getJson(api('public/catalog/compare?plans='.$ids[0]))->assertStatus(422);
});

it('recommends the cheapest plan that meets every need, or the closest with gaps', function () {
    $d = $this->postJson(api('public/catalog/recommend'), ['type' => 'server', 'needs' => ['vcpu' => 3, 'ram_gb' => 6, 'storage_gb' => 100], 'currency' => 'BDT'])->assertOk()->json('data');
    expect($d['match'])->toBe('exact')->and($d['recommended']['slug'])->toBe('vps-4')
        ->and($d['recommended']['reasons'])->toContain('RAM: 8 GB covers your 6 GB')
        ->and(collect($d['alternatives'])->pluck('slug')->all())->not->toContain('vps-4');

    $d = $this->postJson(api('public/catalog/recommend'), ['type' => 'hosting', 'needs' => ['websites' => 500], 'currency' => 'USD'])->assertOk()->json('data');
    expect($d['match'])->toBe('closest')->and($d['recommended'])->toBeNull()->and($d['alternatives'][0]['gaps'][0])->toMatchArray(['need' => 'websites', 'wanted' => 500])
        ->and($d['message'])->toContain('custom quote');

    $d = $this->postJson(api('public/catalog/recommend'), ['type' => 'server', 'needs' => ['vcpu' => 2], 'currency' => 'BDT', 'budget_monthly' => 100000])->json('data');
    expect($d['match'])->toBe('closest'); // vps-2 needs ৳1,450/month, over the ৳1,000 budget
});

it('accepts custom quote requests from the website and lets an organisation respond to the staff quote', function () {
    Notification::fake();
    $payload = ['name' => 'Karim', 'email' => 'Karim@Example.com', 'company' => 'Karim Labs', 'product' => 'gpu', 'plan' => 'gpu-8x',
        'requirements' => 'Eight GPUs for model training, 3-month term, Frankfurt preferred.', 'currency' => 'USD'];
    $this->postJson(api('public/quote-requests'), $payload)->assertUnauthorized();
    $this->postJson(api('public/quote-requests'), $payload + ['website' => 'http://spam'], ['X-Site-Key' => 'test-site-key'])->assertStatus(422);
    $ref = $this->postJson(api('public/quote-requests'), $payload, ['X-Site-Key' => 'test-site-key'])->assertStatus(202)->json('data.reference');
    $q = DB::table('quote_requests')->where('number', $ref)->first();
    expect($q->contact_email)->toBe('karim@example.com')->and($q->plan_id)->not->toBeNull()->and($q->organization_id)->toBeNull();

    // A signed-in member's request belongs to their organisation.
    [$user, $org] = $this->owner();
    $h = ['X-Site-Key' => 'test-site-key'] + $this->bearer($this->signIn($user));
    $ref = $this->postJson(api('public/quote-requests'), $payload + ['organization_id' => $org->id], $h)->assertStatus(202)->json('data.reference');
    $quote = DB::table('quote_requests')->where('number', $ref)->first();
    expect($quote->organization_id)->toBe($org->id);

    // Staff respond; the customer accepts in the portal.
    $staff = $this->bearer($this->staffToken($this->staff('product-manager')));
    $this->postJson(api("staff/catalog/quote-requests/{$quote->id}/respond"), ['currency' => 'USD', 'quoted_recurring' => '5400', 'quoted_setup' => '0', 'quoted_cycle' => 'monthly',
        'quoted_terms' => 'Three-month minimum term, billed monthly.', 'valid_until' => now()->addDays(14)->toIso8601String()], $staff)->assertOk()->assertJsonPath('data.status', 'quoted');
    Notification::assertSentOnDemand(QuoteReady::class);

    $this->app['auth']->forgetGuards();
    $customer = $this->bearer($this->signIn($user));
    $list = $this->getJson(api("organizations/{$org->id}/quotes"), $customer)->assertOk()->json('data');
    expect($list)->toHaveCount(1)->and($list[0]['quote']['recurring_minor'])->toBe(540000);
    $this->postJson(api("organizations/{$org->id}/quotes/{$quote->id}/decision"), ['decision' => 'accept'], $customer)->assertOk()->assertJsonPath('data.status', 'accepted');
    $this->postJson(api("organizations/{$org->id}/quotes/{$quote->id}/decision"), ['decision' => 'decline'], $customer)->assertStatus(409);

    // Another organisation cannot see it.
    [$other, $otherOrg] = $this->owner();
    $this->app['auth']->forgetGuards();
    $this->getJson(api("organizations/{$otherOrg->id}/quotes/{$quote->id}"), $this->bearer($this->signIn($other)))->assertNotFound();
});

it('keeps the website catalog contract while reading structured attributes', function () {
    $plan = $this->getJson(api('public/categories/dedicated/plans'))->assertOk()->json('data.plans.0');
    expect($plan['specs'][0])->toBe(['key' => 'vcpu', 'label' => 'vCPU', 'value' => '8 cores / 16 threads', 'unit' => null])
        ->and($plan['specs'][1])->toBe(['key' => 'ram', 'label' => 'RAM', 'value' => '64', 'unit' => 'GB'])
        ->and($plan['locations'])->toBe(['fra', 'nyc']);
});

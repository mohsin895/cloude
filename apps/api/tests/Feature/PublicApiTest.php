<?php

declare(strict_types=1);

use App\Modules\Cms\Models\Testimonial;
use App\Modules\Marketing\Models\Lead;
use Database\Seeders\DemoContentSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

beforeEach(fn () => $this->seed(DemoContentSeeder::class));

it('lists categories with integer minor-unit starting prices and flags demo data', function () {
    $res = $this->getJson(api('public/categories'))->assertOk()->assertJsonPath('meta.demo', true);
    $shared = collect($res->json('data'))->firstWhere('slug', 'shared-hosting');

    expect($shared['starting_prices'])->toContain(['amount_minor' => 14900, 'currency' => 'BDT', 'cycle' => 'monthly']);
    expect($res->json('data'))->toHaveCount(15);
});

it('returns a category with its plans, prices, locations and order links', function () {
    $res = $this->getJson(api('public/categories/vps/plans'))->assertOk();
    $plan = $res->json('data.plans.0');

    expect($plan)->toHaveKeys(['id', 'slug', 'specs', 'features', 'prices', 'locations', 'availability', 'order_url'])
        ->and($plan['prices'][0]['amount_minor'])->toBeInt()
        ->and($plan['order_url'])->toEndWith('/order/vps/'.$plan['slug']);
});

it('returns 404 problem documents for unknown catalog and content slugs', function () {
    $this->getJson(api('public/categories/unknown/plans'))->assertNotFound()->assertJsonPath('code', 'catalog.category_not_found');
    $this->getJson(api('public/posts/unknown'))->assertNotFound()->assertJsonPath('code', 'cms.post_not_found');
    $this->getJson(api('public/pages/unknown'))->assertNotFound();
});

it('never claims domain availability without a registrar', function () {
    $results = $this->postJson(api('public/domains/check'), ['query' => 'my-shop.com'])->assertOk()->json('data.results');

    expect(collect($results)->pluck('status')->unique()->all())->toBe(['unknown'])
        ->and(collect($results)->pluck('prices')->flatten()->all())->toBe([]);
    $this->postJson(api('public/domains/check'), ['query' => '-bad-.com'])->assertJsonPath('data.results.0.status', 'invalid');
});

it('does not report transfers as eligible without a registrar check', function () {
    $this->postJson(api('public/domains/transfer-check'), ['domain' => 'example.com'])
        ->assertOk()->assertJsonPath('data.eligible', false)->assertJsonPath('data.prices.0.currency', 'BDT');
});

it('lists TLD prices, with manual TLDs flagged', function () {
    $tlds = collect($this->getJson(api('public/tlds'))->assertOk()->json('data'));
    expect($tlds->firstWhere('tld', '.com')['prices'][0]['register_minor'])->toBeInt()
        ->and($tlds->firstWhere('tld', '.com.bd')['manual'])->toBeTrue();
});

it('only publishes testimonials with recorded consent', function () {
    $this->getJson(api('public/testimonials'))->assertOk()->assertJsonCount(0, 'data');

    expect(fn () => DB::transaction(fn () => Testimonial::query()->create(['quote' => 'Great', 'author_name' => 'A', 'published' => true])))
        ->toThrow(QueryException::class);
});

it('paginates posts and serves KB, FAQs and legal pages', function () {
    $this->getJson(api('public/posts'))->assertOk()->assertJsonStructure(['data' => ['items', 'page', 'pages', 'total']]);
    $this->getJson(api('public/kb/categories'))->assertOk()->assertJsonStructure(['data' => [['slug', 'articles']]]);
    $this->getJson(api('public/faqs?scope=does-not-exist'))->assertOk(); // falls back to general
    $this->getJson(api('public/pages/terms-of-service'))->assertOk()->assertJsonPath('data.status', 'draft');
    $this->getJson(api('public/site'))->assertOk()->assertJsonPath('data.sla.uptime_target_percent', null);
});

it('accepts contact messages only from the website', function () {
    $payload = ['name' => 'Karim', 'email' => 'karim@example.com', 'topic' => 'sales', 'message' => 'We need 20 VPS servers.'];

    $this->postJson(api('public/contact'), $payload)->assertUnauthorized()->assertJsonPath('code', 'auth.site_key_invalid');
    $ref = $this->postJson(api('public/contact'), $payload, ['X-Site-Key' => 'test-site-key'])->assertStatus(202)->json('data.reference');

    expect(Lead::query()->where('reference', $ref)->value('email'))->toBe('karim@example.com');
});

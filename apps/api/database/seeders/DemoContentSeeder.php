<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Core\Support\Money\MoneyMath;
use App\Modules\Administration\Models\Setting;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductGroup;
use App\Modules\Cms\Models\CmsPage;
use App\Modules\Cms\Models\Faq;
use App\Modules\Cms\Models\KbArticle;
use App\Modules\Cms\Models\KbCategory;
use App\Modules\Cms\Models\Post;
use App\Modules\Cms\Models\PostCategory;
use App\Modules\Domains\Models\Tld;
use App\Modules\Domains\Models\TldPrice;
use App\Modules\Pricing\Models\PlanPrice;
use App\Modules\Providers\Models\Location;
use App\Modules\Providers\Models\Provider;
use App\Modules\Provisioning\Models\PlanProviderMapping;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * DEVELOPMENT / TESTING ONLY. Loads the Phase 02 demo data (data/demo.json, generated from
 * apps/mock-api) so the website renders against the real API. Prices, plans and locations here are
 * placeholders, not Nelsis Limited's offer. While loaded, every response carries meta.demo = true and
 * the website shows its "Demo data" banner.
 */
class DemoContentSeeder extends Seeder
{
    private const GROUPS = ['hosting' => 'Hosting', 'server' => 'Servers', 'email' => 'Email', 'addon' => 'Add-ons', 'service' => 'Managed services'];

    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('DemoContentSeeder only runs in local or testing environments.');
        }
        $d = json_decode((string) file_get_contents(__DIR__.'/data/demo.json'), true, 32, JSON_THROW_ON_ERROR);
        $from = CarbonImmutable::now()->subDay()->startOfDay();

        Setting::query()->updateOrCreate(['group' => 'system', 'key' => 'demo_data'], ['value' => true, 'is_secret' => false]);
        Setting::query()->updateOrCreate(['group' => 'site', 'key' => 'support_email'], ['value' => 'support@example.com', 'is_secret' => false]);
        Setting::query()->updateOrCreate(['group' => 'site', 'key' => 'support_hours'], ['value' => 'Support hours are set by Nelsis Limited (demo)', 'is_secret' => false]);

        // Locations
        $locations = [];
        foreach ($d['locations'] as $i => $l) {
            $locations[$l['code']] = Location::query()->updateOrCreate(['code' => $l['code']], [
                'city' => $l['city'], 'country_code' => $l['country_code'], 'region' => $l['region'],
                'lat' => (string) $l['lat'], 'lon' => (string) $l['lon'], 'status' => $l['status'], 'sort' => $i,
            ]);
        }
        $manual = Provider::query()->where('adapter', 'manual')->firstOrFail()->accounts()->firstOrFail();

        // Catalog
        $groups = [];
        foreach (self::GROUPS as $kind => $name) {
            $groups[$kind] = ProductGroup::query()->updateOrCreate(['slug' => Str::slug($name)], ['name' => $name, 'sort' => count($groups), 'visible' => true]);
        }
        foreach ($d['categories'] as $ci => $c) {
            $product = Product::query()->updateOrCreate(['slug' => $c['slug']], [
                'product_group_id' => $groups[$c['kind']]->id, 'name' => $c['name'], 'kind' => $c['kind'],
                'summary' => $c['summary'], 'status' => 'active', 'requires_domain' => $c['kind'] === 'hosting', 'sort' => $ci,
            ]);
            foreach ($c['plans'] as $pi => $p) {
                $plan = Plan::query()->updateOrCreate(['product_id' => $product->id, 'slug' => $p['slug']], [
                    'name' => $p['name'], 'tagline' => $p['tagline'], 'featured' => $p['featured'], 'availability' => $p['availability'],
                    'specs' => $p['specs'], 'features' => $p['features'], 'status' => 'active', 'sort' => $pi,
                ]);
                foreach ($p['prices'] as $price) {
                    PlanPrice::query()->updateOrCreate(
                        ['plan_id' => $plan->id, 'cycle' => $price['cycle'], 'currency' => $price['currency'], 'effective_from' => $from],
                        [
                            'amount' => self::decimal($price['amount_minor'], $price['currency']),
                            'setup_fee' => self::decimal($price['setup_fee_minor'], $price['currency']),
                            'regular_amount' => $price['regular_amount_minor'] === null ? null : self::decimal($price['regular_amount_minor'], $price['currency']),
                        ],
                    );
                }
                foreach ($p['locations'] as $code) {
                    if (isset($locations[$code])) {
                        PlanProviderMapping::query()->updateOrCreate(
                            ['plan_id' => $plan->id, 'provider_account_id' => $manual->id, 'location_id' => $locations[$code]->id],
                            ['upstream_ref' => 'manual', 'active' => true],
                        );
                    }
                }
            }
        }

        // Domains
        foreach ($d['tlds'] as $ti => $t) {
            $tld = Tld::query()->updateOrCreate(['tld' => $t['tld']], ['privacy_available' => $t['privacy_available'], 'manual' => $t['manual'], 'active' => true, 'sort' => $ti]);
            foreach ($t['prices'] as $row) {
                foreach (['register', 'renew', 'transfer'] as $action) {
                    if ($row[$action.'_minor'] !== null) {
                        TldPrice::query()->updateOrCreate(
                            ['tld_id' => $tld->id, 'currency' => $row['currency'], 'action' => $action, 'years' => 1],
                            ['amount' => self::decimal($row[$action.'_minor'], $row['currency']), 'promo' => $action === 'register' && $t['promo']],
                        );
                    }
                }
            }
        }

        // CMS
        foreach ($d['posts'] as $p) {
            $cat = PostCategory::query()->firstOrCreate(['slug' => Str::slug($p['category'])], ['name' => $p['category']]);
            Post::query()->updateOrCreate(['slug' => $p['slug']], [
                'post_category_id' => $cat->id, 'title' => $p['title'], 'excerpt' => $p['excerpt'], 'body_md' => $p['body_md'],
                'author_name' => $p['author'], 'status' => 'published', 'published_at' => CarbonImmutable::parse($p['published_at'], 'UTC'),
                'reading_minutes' => $p['reading_minutes'],
            ]);
        }
        foreach ($d['kb'] as $ci => $c) {
            $cat = KbCategory::query()->updateOrCreate(['slug' => $c['slug']], ['name' => $c['name'], 'description' => $c['description'], 'sort' => $ci]);
            foreach ($c['articles'] as $ai => $a) {
                KbArticle::query()->updateOrCreate(['slug' => $a['slug']], [
                    'kb_category_id' => $cat->id, 'title' => $a['title'], 'summary' => $a['summary'], 'body_md' => $a['body_md'],
                    'status' => 'published', 'published_at' => CarbonImmutable::parse($a['updated_at'], 'UTC'), 'sort' => $ai,
                ]);
            }
        }
        foreach ($d['faqs'] as $scope => $items) {
            foreach ($items as $i => $f) {
                Faq::query()->updateOrCreate(['scope' => $scope, 'question' => $f['question']], ['answer_md' => $f['answer_md'], 'sort' => $i, 'published' => true]);
            }
        }
        $this->call(DemoCatalogSeeder::class); // Phase 06: attributes, options, add-ons, promotions, capacity (demo)
        $this->call(DemoEmailPackagesSeeder::class); // Phase 12: email package limits (demo)
        $this->call(DemoCommerceSeeder::class); // Phase 07: development billing entity, payment sandbox, demo bank details

        foreach ($d['pages'] as $slug => $p) {
            CmsPage::query()->updateOrCreate(['slug' => $slug], [
                'title' => $p['title'], 'body_md' => $p['body_md'], 'status' => $p['status'], 'version' => $p['version'],
                'effective_date' => $p['effective_date'],
            ]);
        }
    }

    /** Integer minor units to a DECIMAL(19,4) string, using the currency's minor unit; no floats involved. */
    private static function decimal(int $minor, string $currency): string
    {
        return MoneyMath::toDecimalString(MoneyMath::fromMinor($minor, $currency));
    }
}

<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Modules\Catalog\Models\Addon;
use App\Modules\Catalog\Models\CatalogAttribute;
use App\Modules\Catalog\Models\ConfigurableOption;
use App\Modules\Catalog\Models\ConfigurableOptionValue;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Models\PlanAttributeValue;
use App\Modules\Catalog\Models\PlanLocation;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Services\Attributes;
use App\Modules\Pricing\Models\Coupon;
use App\Modules\Pricing\Models\OptionPrice;
use App\Modules\Pricing\Models\PricingRegion;
use App\Modules\Pricing\Models\TaxRate;
use App\Modules\Providers\Models\Location;
use App\Modules\Provisioning\Models\CapacityPool;
use App\Modules\Provisioning\Models\PlanResourceRequirement;
use Brick\Math\BigDecimal;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * DEVELOPMENT AND TESTS ONLY. Turns the Phase 02 demo catalog into a fully configured Phase 06
 * catalog so every engine feature can be exercised: typed attributes from the demo specs, plan
 * locations, configurable options, add-ons, a pricing region, a tax rule, promotions and capacity
 * pools. Everything is labelled "(demo)". None of it is real pricing, tax advice or capacity: in
 * production staff enter these in the admin console.
 */
class DemoCatalogSeeder extends Seeder
{
    /** product slug → attribute set */
    private const SETS = [
        'shared-hosting' => 'hosting', 'wordpress-hosting' => 'hosting', 'cloud-hosting' => 'hosting', 'reseller-hosting' => 'hosting', 'business-hosting' => 'hosting',
        'vps' => 'server', 'vds' => 'server', 'dedicated' => 'server', 'gpu' => 'gpu', 'custom' => 'server',
        'business-email' => 'email', 'ssl' => 'ssl', 'cdn' => 'cdn', 'backup' => 'backup', 'managed-cloud' => 'generic',
    ];

    /** demo spec key → attribute key, per set */
    private const SPEC_KEYS = [
        'hosting' => ['email' => 'email_accounts'],
        'server' => ['cpu' => 'vcpu', 'port' => 'port_speed'],
        'gpu' => ['gpu' => 'gpu_count', 'cpu' => 'vcpu'],
        'email' => ['storage' => 'storage_per_mailbox'],
        'ssl' => ['coverage' => 'domains_covered'],
    ];

    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('DemoCatalogSeeder only runs in local or testing environments.');
        }
        $this->call(CatalogAttributesSeeder::class);
        $locations = Location::query()->get()->keyBy('code');
        $d = json_decode((string) file_get_contents(__DIR__.'/data/demo.json'), true, 32, JSON_THROW_ON_ERROR);

        foreach ($d['categories'] as $c) {
            $set = self::SETS[$c['slug']] ?? 'generic';
            $product = Product::query()->where('slug', $c['slug'])->firstOrFail();
            $isServer = in_array($set, ['server', 'gpu'], true);
            $product->update([
                'attribute_set' => $set, 'requires_location' => $isServer,
                'quote_only' => in_array($c['slug'], ['custom', 'managed-cloud'], true),
                'search_keywords' => match ($set) {
                    'hosting' => 'website hosting cpanel wordpress php mysql', 'server' => 'vps vds virtual server cloud server root linux windows',
                    'gpu' => 'gpu ai machine learning training inference cuda', 'email' => 'mail mailbox business email', default => null,
                },
            ]);
            $defs = CatalogAttribute::query()->where('attribute_set', $set)->get()->keyBy('key');
            foreach ($c['plans'] as $p) {
                $plan = Plan::query()->where(['product_id' => $product->id, 'slug' => $p['slug']])->firstOrFail();
                foreach ($p['specs'] as $spec) {
                    $key = self::SPEC_KEYS[$set][$spec['key']] ?? $spec['key'];
                    if ($def = $defs->get($key)) {
                        $this->value($plan, $def, (string) $spec['value']);
                    }
                }
                foreach ($this->extras($c['slug'], $p['slug']) as $key => $value) {
                    if ($def = $defs->get($key)) {
                        $this->value($plan, $def, $value);
                    }
                }
                if (in_array($set, ['hosting', 'server', 'gpu'], true)) {
                    foreach ($p['locations'] as $i => $code) {
                        if ($loc = $locations->get($code)) {
                            PlanLocation::query()->updateOrCreate(['plan_id' => $plan->id, 'location_id' => $loc->id], ['status' => 'available', 'sort' => $i]);
                        }
                    }
                }
            }
        }

        $this->options();
        $this->addons();
        $this->regionsTaxAndPromotions();
        $this->capacity($locations);
    }

    /** Stores one attribute value parsed from demo text ("Unlimited", "Unmetered", "300,000", "8 × data-center GPU", "Quoted"). */
    private function value(Plan $plan, CatalogAttribute $def, string $raw): void
    {
        $attrs = ['value_number' => null, 'value_text' => null, 'value_bool' => null, 'value_list' => null, 'unlimited' => false, 'display' => null];
        if (in_array(strtolower($raw), ['unlimited', 'unmetered'], true)) {
            $attrs['unlimited'] = true;
            $attrs['display'] = strtolower($raw) === 'unmetered' ? 'Unmetered' : null;
        } elseif (in_array($def->data_type, ['integer', 'decimal'], true)) {
            if (preg_match('/^[\d,]+(\.\d+)?$/', $raw)) {
                $attrs['value_number'] = str_replace(',', '', $raw);
            } else {
                // Descriptive text keeps its wording; a number is taken only when its meaning is unambiguous.
                $attrs['display'] = $raw;
                if ($def->key === 'vcpu' && preg_match('/(\d+)\s*threads/', $raw, $m)) {
                    $attrs['value_number'] = $m[1]; // "12 cores / 24 threads" → 24 vCPU
                } elseif ($def->key === 'gpu_count' && preg_match('/^(\d+)\s*×/u', $raw, $m)) {
                    $attrs['value_number'] = $m[1]; // "8 × data-center GPU" → 8
                }
            }
        } elseif ($def->data_type === 'boolean') {
            $attrs['value_bool'] = in_array(strtolower($raw), ['1', 'yes', 'true', 'included'], true);
        } elseif ($def->data_type === 'list') {
            $attrs['value_list'] = array_map('trim', explode(',', $raw));
        } else {
            $attrs['value_text'] = $raw;
        }
        PlanAttributeValue::query()->updateOrCreate(['plan_id' => $plan->id, 'catalog_attribute_id' => $def->id], $attrs);
    }

    /** Demo attribute values the Phase 02 specs did not carry. @return array<string, string> */
    private function extras(string $product, string $plan): array
    {
        return match ($product) {
            'shared-hosting', 'wordpress-hosting', 'business-hosting' => ['ssl' => 'Free SSL for every site', 'backup' => 'Daily, 14 days kept', 'databases' => 'Unlimited'],
            'cloud-hosting' => ['ssl' => 'Free SSL for every site', 'backup' => 'Daily, 30 days kept', 'databases' => 'Unlimited', 'email_accounts' => 'Unlimited'],
            'reseller-hosting' => ['ssl' => 'Free SSL for every site', 'backup' => 'Daily, 14 days kept'],
            'vps' => ['ipv4' => '1', 'virtualization' => 'KVM', 'management' => 'Unmanaged', 'os' => 'Ubuntu, Debian, AlmaLinux, Rocky Linux', 'port_speed' => '1'],
            'vds' => ['ipv4' => '1', 'virtualization' => 'KVM with dedicated cores', 'management' => 'Unmanaged', 'os' => 'Ubuntu, Debian, AlmaLinux, Rocky Linux, Windows Server', 'port_speed' => '1'],
            'dedicated' => ['ipv4' => '1', 'virtualization' => 'Bare metal', 'management' => 'Unmanaged', 'os' => 'Ubuntu, Debian, AlmaLinux, Rocky Linux, Windows Server', 'bandwidth' => '30'],
            'gpu' => ['gpu_model' => 'Data-centre GPU (model confirmed with the order)', 'billing_unit' => 'Monthly'],
            'business-email' => ['mailboxes' => '1', 'domains' => $plan === 'mail-pro' ? '5' : '1', 'security' => 'Spam filtering, Virus scanning, SPF/DKIM/DMARC, Two-factor authentication'],
            'ssl' => ['validation' => $plan === 'ov' ? 'Organisation (OV)' : 'Domain (DV)', 'wildcard' => $plan === 'wildcard' ? 'yes' : 'no', 'domains_covered' => '1'],
            'backup' => ['frequency' => 'Daily'],
            default => [],
        };
    }

    private function options(): void
    {
        $servers = Product::query()->whereIn('slug', ['vps', 'vds', 'dedicated'])->get();
        foreach ($servers as $product) {
            $os = ConfigurableOption::query()->updateOrCreate(['product_id' => $product->id, 'key' => 'os'], ['label' => 'Operating system', 'type' => 'select', 'required' => true, 'sort' => 0, 'active' => true]);
            foreach ([['ubuntu-24-04', 'Ubuntu 24.04 LTS', true], ['debian-12', 'Debian 12'], ['almalinux-9', 'AlmaLinux 9'], ['rocky-9', 'Rocky Linux 9']] as $i => $v) {
                ConfigurableOptionValue::query()->updateOrCreate(['configurable_option_id' => $os->id, 'value' => $v[0]], ['label' => $v[1], 'sort' => $i, 'is_default' => $v[2] ?? false, 'active' => true, 'metadata' => ['os_template' => $v[0]]]);
            }
            if ($product->slug !== 'vps') {
                $win = ConfigurableOptionValue::query()->updateOrCreate(['configurable_option_id' => $os->id, 'value' => 'windows-2022'], ['label' => 'Windows Server 2022 (licence billed monthly)', 'sort' => 9, 'active' => true, 'metadata' => ['os_template' => 'windows-2022']]);
                $this->optionPrices($win->id, ['BDT' => '2500', 'USD' => '22']);
            }
            $mgmt = ConfigurableOption::query()->updateOrCreate(['product_id' => $product->id, 'key' => 'management'], ['label' => 'Management level', 'type' => 'select', 'required' => true, 'sort' => 1, 'active' => true,
                'description' => 'Managed plans include OS updates, monitoring and help with your stack.']);
            ConfigurableOptionValue::query()->updateOrCreate(['configurable_option_id' => $mgmt->id, 'value' => 'unmanaged'], ['label' => 'Unmanaged', 'sort' => 0, 'is_default' => true, 'active' => true]);
            $managed = ConfigurableOptionValue::query()->updateOrCreate(['configurable_option_id' => $mgmt->id, 'value' => 'managed'], ['label' => 'Managed', 'sort' => 1, 'active' => true]);
            $this->optionPrices($managed->id, ['BDT' => '3000', 'USD' => '25']);
            $ip = ConfigurableOption::query()->updateOrCreate(['product_id' => $product->id, 'key' => 'extra_ipv4'], ['label' => 'Additional IPv4 addresses', 'type' => 'quantity', 'required' => false, 'sort' => 2, 'active' => true,
                'unit' => 'IPs', 'min_quantity' => 0, 'max_quantity' => 8, 'step' => 1]);
            $ipv = ConfigurableOptionValue::query()->updateOrCreate(['configurable_option_id' => $ip->id, 'value' => 'ipv4'], ['label' => 'IPv4 address', 'sort' => 0, 'active' => true]);
            $this->optionPrices($ipv->id, ['BDT' => '350', 'USD' => '3'], setup: ['BDT' => '200', 'USD' => '2']);
            $bk = ConfigurableOption::query()->updateOrCreate(['product_id' => $product->id, 'key' => 'backups'], ['label' => 'Automatic backups', 'type' => 'boolean', 'required' => false, 'sort' => 3, 'active' => true,
                'description' => 'Daily snapshots kept for 7 days.']);
            $bkv = ConfigurableOptionValue::query()->updateOrCreate(['configurable_option_id' => $bk->id, 'value' => 'yes'], ['label' => 'Daily snapshots', 'sort' => 0, 'active' => true]);
            $this->optionPrices($bkv->id, ['BDT' => '400', 'USD' => '4']);
        }
    }

    /** Monthly demo prices, with multi-month cycles as whole multiples (no cycle discount on options). */
    private function optionPrices(string $valueId, array $monthly, array $setup = []): void
    {
        foreach (['monthly' => 1, 'quarterly' => 3, 'semiannual' => 6, 'annual' => 12, 'biennial' => 24, 'triennial' => 36] as $cycle => $months) {
            foreach ($monthly as $cur => $amount) {
                OptionPrice::query()->updateOrCreate(['configurable_option_value_id' => $valueId, 'cycle' => $cycle, 'currency' => $cur],
                    ['amount' => (string) BigDecimal::of($amount)->multipliedBy($months), 'setup_fee' => $setup[$cur] ?? '0']);
            }
        }
    }

    private function addons(): void
    {
        $servers = Product::query()->whereIn('slug', ['vps', 'vds', 'dedicated', 'gpu'])->pluck('id');
        $hosting = Product::query()->where('attribute_set', 'hosting')->pluck('id');
        $defs = [
            ['priority-support', 'Priority support (demo)', 'Faster first response on tickets for this service.', 'recurring', $servers->merge($hosting), ['BDT' => '1500', 'USD' => '12'], null],
            ['migration', 'Website migration (demo)', 'Our team moves your existing site and email.', 'one_time', $hosting, ['BDT' => '2000', 'USD' => '20'], null],
            ['dedicated-ip', 'Dedicated IP (demo)', 'A dedicated IPv4 address for your hosting account.', 'recurring', $hosting, ['BDT' => '400', 'USD' => '4'], 1],
        ];
        foreach ($defs as $i => [$slug, $name, $desc, $billing, $products, $monthly, $max]) {
            $addon = Addon::query()->updateOrCreate(['slug' => $slug], ['name' => $name, 'description' => $desc, 'billing' => $billing, 'status' => 'active', 'visibility' => 'public', 'max_quantity' => $max ?? 1, 'sort' => $i]);
            $addon->products()->syncWithoutDetaching($products->all());
            foreach ($monthly as $cur => $amount) {
                if ($billing === 'one_time') {
                    DB::table('addon_prices')->updateOrInsert(['addon_id' => $addon->id, 'cycle' => null, 'currency' => $cur], ['id' => strtolower((string) Str::ulid()), 'amount' => $amount, 'setup_fee' => '0', 'created_at' => now(), 'updated_at' => now()]);

                    continue;
                }
                foreach (['monthly' => 1, 'quarterly' => 3, 'semiannual' => 6, 'annual' => 12, 'biennial' => 24, 'triennial' => 36] as $cycle => $months) {
                    DB::table('addon_prices')->updateOrInsert(['addon_id' => $addon->id, 'cycle' => $cycle, 'currency' => $cur], ['id' => strtolower((string) Str::ulid()), 'amount' => (string) BigDecimal::of($amount)->multipliedBy($months), 'setup_fee' => '0', 'created_at' => now(), 'updated_at' => now()]);
                }
            }
        }
    }

    private function regionsTaxAndPromotions(): void
    {
        PricingRegion::query()->updateOrCreate(['code' => 'bd'], ['name' => 'Bangladesh (demo)', 'country_codes' => ['BD'], 'default_currency' => 'BDT', 'active' => true, 'sort' => 0]);
        PricingRegion::query()->updateOrCreate(['code' => 'south-asia'], ['name' => 'South Asia (demo)', 'country_codes' => ['IN', 'NP', 'LK', 'BT', 'MV'], 'default_currency' => 'USD', 'active' => true, 'sort' => 1]);
        TaxRate::query()->updateOrCreate(['country_code' => 'BD', 'region' => null, 'name' => 'VAT (demo rule)'],
            ['rate_percent' => '15', 'inclusive' => false, 'effective_from' => '2024-07-01', 'active' => true, 'priority' => 0]);
        Coupon::query()->updateOrCreate(['name' => 'Annual server saving (demo)', 'kind' => 'automatic'], [
            'code' => null, 'description' => '10% off the first year of VPS and VDS plans billed yearly.', 'type' => 'percent', 'value' => '10',
            'applies_to' => ['products' => Product::query()->whereIn('slug', ['vps', 'vds'])->pluck('id')->all(), 'cycles' => ['annual']],
            'first_cycle_only' => true, 'active' => true, 'priority' => 10,
        ]);
        Coupon::query()->updateOrCreate(['code' => 'WELCOME10'], [
            'kind' => 'code', 'name' => 'Welcome offer (demo)', 'description' => '10% off your first payment.', 'type' => 'percent', 'value' => '10',
            'first_cycle_only' => true, 'new_customers_only' => true, 'per_customer_limit' => 1, 'active' => true, 'priority' => 5,
        ]);
        Coupon::query()->updateOrCreate(['code' => 'BDT500'], [
            'kind' => 'code', 'name' => '৳500 off (demo)', 'description' => '৳500 off any plan priced in BDT.', 'type' => 'fixed', 'value' => '500', 'currency' => 'BDT',
            'first_cycle_only' => true, 'active' => true, 'stackable' => true, 'priority' => 1,
        ]);
    }

    /** Demo capacity pools for VPS/VDS in two locations, so availability and "sold out" can be tested. */
    private function capacity($locations): void
    {
        $plans = Plan::query()->join('products', 'products.id', '=', 'plans.product_id')->whereIn('products.slug', ['vps', 'vds'])->get(['plans.id', 'plans.slug']);
        $attrs = app(Attributes::class)->forPlans($plans->pluck('id')->all());
        foreach ($plans as $plan) {
            foreach (['vcpu' => 'vcpu', 'ram_gb' => 'ram'] as $resource => $key) {
                $units = (int) (Attributes::amount($attrs[$plan->id] ?? [], $key) ?? 0);
                if ($units > 0) {
                    PlanResourceRequirement::query()->updateOrCreate(['plan_id' => $plan->id, 'resource' => $resource], ['units' => $units]);
                }
            }
        }
        foreach (['sin' => [256, 1024], 'fra' => [512, 2048]] as $code => [$vcpu, $ram]) {
            if ($loc = $locations->get($code)) {
                CapacityPool::query()->updateOrCreate(['location_id' => $loc->id, 'resource' => 'vcpu'], ['label' => 'Virtualisation vCPU (demo)', 'total_units' => $vcpu, 'reserved_units' => 16, 'source' => 'manual', 'notes' => 'Demo figure for development, not real capacity.']);
                CapacityPool::query()->updateOrCreate(['location_id' => $loc->id, 'resource' => 'ram_gb'], ['label' => 'Virtualisation RAM GB (demo)', 'total_units' => $ram, 'reserved_units' => 64, 'source' => 'manual', 'notes' => 'Demo figure for development, not real capacity.']);
            }
        }
        // NYC deliberately has no pool: plans there show "capacity confirmed before provisioning".
    }
}

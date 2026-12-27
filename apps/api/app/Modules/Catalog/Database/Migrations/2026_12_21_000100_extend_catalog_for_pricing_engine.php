<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Phase 06: the catalog becomes fully admin-managed.
 *
 *  - Typed package attributes (catalog_attributes + plan_attribute_values) per attribute set
 *    (hosting, server, gpu, email, generic), used for specs, comparison, search and recommendation.
 *  - Visibility on categories, products and plans; quote-only products for custom/enterprise work.
 *  - Billing cycles as an editable reference table; pricing regions (country groups) for regional
 *    prices; plan prices keyed by region; option setup fees; quantity limits on options.
 *  - Add-ons with their own recurring or one-time prices, offered per product.
 *  - Promotions: coupons gain automatic (code-less) promotions, stacking, priority, term and region rules.
 *  - Tax rules gain a tax class and a priority.
 *  - Availability: plan_locations (per-location status) and capacity pools that staff enter by hand
 *    (or a provider sync fills later); plans declare the resources one instance consumes.
 *  - Enterprise: per-organisation price overrides and quote requests.
 *
 * Nothing here holds provider capacity: pools start empty and a plan whose pools are missing is
 * reported as "capacity not tracked", never as available stock.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_groups', function (Blueprint $table) {
            $table->string('summary', 300)->nullable();
            $table->string('icon', 40)->nullable();
        });

        Schema::table('products', function (Blueprint $table) {
            $table->string('attribute_set', 40)->default('generic');
            $table->enum('visibility', ['public', 'unlisted', 'hidden'])->default('public');
            $table->boolean('requires_location')->default(false);
            $table->boolean('quote_only')->default(false);
            $table->string('tax_class', 40)->default('standard');
            $table->text('search_keywords')->nullable();
        });

        Schema::table('plans', function (Blueprint $table) {
            $table->enum('visibility', ['public', 'unlisted', 'hidden'])->default('public');
            $table->string('description', 2000)->nullable();
        });

        Schema::create('catalog_attributes', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('attribute_set', 40);
            $table->string('key', 60);
            $table->string('label', 120);
            $table->enum('data_type', ['integer', 'decimal', 'text', 'boolean', 'enum', 'list']);
            $table->string('unit', 20)->nullable();
            $table->jsonb('options')->nullable(); // allowed values for enum/list
            $table->string('help', 300)->nullable();
            $table->boolean('filterable')->default(false);
            $table->boolean('comparable')->default(true);
            $table->boolean('highlight')->default(false); // shown on plan cards
            $table->integer('sort')->default(0);
            $table->unique(['attribute_set', 'key']);
            $table->timestampsTz();
        });

        Schema::create('plan_attribute_values', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('plan_id')->constrained('plans')->cascadeOnDelete();
            $table->foreignUlid('catalog_attribute_id')->constrained('catalog_attributes')->restrictOnDelete();
            $table->decimal('value_number', 18, 4)->nullable(); // a measurement, not money (money is 19,4)
            $table->string('value_text', 500)->nullable();
            $table->boolean('value_bool')->nullable();
            $table->jsonb('value_list')->nullable();
            $table->boolean('unlimited')->default(false);
            $table->string('display', 120)->nullable(); // optional wording override, e.g. "Fair use"
            $table->unique(['plan_id', 'catalog_attribute_id']);
            $table->timestampsTz();
        });

        Schema::create('billing_cycles', function (Blueprint $table) {
            $table->string('code', 20)->primary();
            $table->string('label', 60);
            $table->integer('months')->default(0); // 0 for hourly
            $table->boolean('active')->default(true);
            $table->integer('sort')->default(0);
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE billing_cycles ADD CONSTRAINT billing_cycles_code_known CHECK (code IN ('hourly','monthly','quarterly','semiannual','annual','biennial','triennial'))");
        DB::statement('ALTER TABLE billing_cycles ADD CONSTRAINT billing_cycles_months_non_negative CHECK (months >= 0)');
        // The seven cycles the billing engine understands (reference data; staff edit labels, order and active).
        $now = now();
        foreach ([['hourly', 'Hourly', 0], ['monthly', 'Monthly', 1], ['quarterly', 'Quarterly', 3], ['semiannual', 'Every 6 months', 6], ['annual', 'Yearly', 12], ['biennial', 'Every 2 years', 24], ['triennial', 'Every 3 years', 36]] as $i => [$code, $label, $months]) {
            DB::table('billing_cycles')->insert(['code' => $code, 'label' => $label, 'months' => $months, 'active' => true, 'sort' => $i, 'created_at' => $now, 'updated_at' => $now]);
        }
        DB::statement('ALTER TABLE plan_prices ADD CONSTRAINT plan_prices_cycle_fk FOREIGN KEY (cycle) REFERENCES billing_cycles(code) ON UPDATE CASCADE ON DELETE RESTRICT');
        DB::statement('ALTER TABLE option_prices ADD CONSTRAINT option_prices_cycle_fk FOREIGN KEY (cycle) REFERENCES billing_cycles(code) ON UPDATE CASCADE ON DELETE RESTRICT');

        Schema::create('pricing_regions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('code', 40)->unique();
            $table->string('name', 120);
            $table->jsonb('country_codes'); // ISO 3166-1 alpha-2 list
            $table->currencyCode('default_currency');
            $table->boolean('active')->default(true);
            $table->integer('sort')->default(0);
            $table->timestampsTz();
        });

        Schema::table('plan_prices', function (Blueprint $table) {
            $table->foreignUlid('pricing_region_id')->nullable()->constrained('pricing_regions')->restrictOnDelete();
            $table->string('label', 120)->nullable(); // e.g. "Launch offer" on a promotional price row
        });
        DB::statement('ALTER TABLE plan_prices DROP CONSTRAINT IF EXISTS plan_prices_plan_id_cycle_currency_effective_from_unique');
        // One regular (open-ended) row and one promotional window may start at the same moment.
        DB::statement('CREATE UNIQUE INDEX plan_prices_unique_window ON plan_prices (plan_id, pricing_region_id, cycle, currency, effective_from, (effective_to IS NULL)) NULLS NOT DISTINCT');

        Schema::table('configurable_options', function (Blueprint $table) {
            $table->string('description', 300)->nullable();
            $table->string('unit', 20)->nullable();
            $table->integer('min_quantity')->nullable();
            $table->integer('max_quantity')->nullable();
            $table->integer('step')->default(1);
            $table->jsonb('plan_ids')->nullable(); // null = every plan of the product
            $table->boolean('active')->default(true);
        });
        DB::statement('ALTER TABLE configurable_options ADD CONSTRAINT configurable_options_quantity_range CHECK (min_quantity IS NULL OR max_quantity IS NULL OR max_quantity >= min_quantity)');
        DB::statement('ALTER TABLE configurable_options ADD CONSTRAINT configurable_options_step_positive CHECK (step > 0)');

        Schema::table('configurable_option_values', function (Blueprint $table) {
            $table->boolean('is_default')->default(false);
            $table->boolean('active')->default(true);
            $table->jsonb('metadata')->nullable(); // e.g. {"os_template":"ubuntu-24-04"}
        });

        Schema::table('option_prices', function (Blueprint $table) {
            $table->money('setup_fee')->default('0');
        });
        DB::statement('ALTER TABLE option_prices ADD CONSTRAINT option_prices_setup_fee_non_negative CHECK (setup_fee >= 0)');

        Schema::create('addons', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('slug', 80)->unique();
            $table->string('name', 120);
            $table->string('description', 500)->nullable();
            $table->enum('billing', ['recurring', 'one_time']);
            $table->enum('status', ['draft', 'active', 'retired'])->default('draft');
            $table->enum('visibility', ['public', 'unlisted', 'hidden'])->default('public');
            $table->integer('max_quantity')->default(1);
            $table->string('tax_class', 40)->default('standard');
            $table->integer('sort')->default(0);
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE addons ADD CONSTRAINT addons_max_quantity_positive CHECK (max_quantity >= 1)');

        Schema::create('addon_product', function (Blueprint $table) {
            $table->foreignUlid('addon_id')->constrained('addons')->cascadeOnDelete();
            $table->foreignUlid('product_id')->constrained('products')->cascadeOnDelete();
            $table->primary(['addon_id', 'product_id']);
        });

        Schema::create('addon_prices', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('addon_id')->constrained('addons')->cascadeOnDelete();
            $table->string('cycle', 20)->nullable(); // null for one-time add-ons
            $table->currencyCode('currency');
            $table->money('amount');
            $table->money('setup_fee')->default('0');
            $table->timestampsTz();
        });
        DB::statement('CREATE UNIQUE INDEX addon_prices_unique ON addon_prices (addon_id, cycle, currency) NULLS NOT DISTINCT');
        DB::statement('ALTER TABLE addon_prices ADD CONSTRAINT addon_prices_amounts CHECK (amount >= 0 AND setup_fee >= 0)');
        DB::statement('ALTER TABLE addon_prices ADD CONSTRAINT addon_prices_cycle_fk FOREIGN KEY (cycle) REFERENCES billing_cycles(code) ON UPDATE CASCADE ON DELETE RESTRICT');

        // Promotions: a coupon with a code, or an automatic promotion without one.
        DB::statement('ALTER TABLE coupons ALTER COLUMN code DROP NOT NULL');
        Schema::table('coupons', function (Blueprint $table) {
            $table->string('name', 120)->nullable();
            $table->string('description', 300)->nullable();
            $table->enum('kind', ['code', 'automatic'])->default('code');
            $table->boolean('stackable')->default(false);
            $table->integer('priority')->default(0);
            $table->boolean('new_customers_only')->default(false);
            $table->integer('min_term_months')->nullable();
            $table->integer('recurring_cycles')->nullable(); // with first_cycle_only = false: null = for the life of the subscription
            $table->jsonb('countries')->nullable(); // null = everywhere
            $table->boolean('applies_to_setup')->default(false);
        });
        DB::statement("ALTER TABLE coupons ADD CONSTRAINT coupons_code_matches_kind CHECK ((kind = 'code') = (code IS NOT NULL))");
        DB::statement('ALTER TABLE coupons ADD CONSTRAINT coupons_window CHECK (ends_at IS NULL OR starts_at IS NULL OR ends_at > starts_at)');
        DB::statement('ALTER TABLE coupons ADD CONSTRAINT coupons_recurring_cycles_positive CHECK (recurring_cycles IS NULL OR recurring_cycles >= 1)');

        Schema::table('tax_rates', function (Blueprint $table) {
            $table->string('tax_class', 40)->nullable(); // null = every class
            $table->integer('priority')->default(0);
        });

        Schema::create('plan_locations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('plan_id')->constrained('plans')->cascadeOnDelete();
            $table->foreignUlid('location_id')->constrained('locations')->restrictOnDelete();
            $table->enum('status', ['available', 'limited', 'sold_out', 'hidden'])->default('available');
            $table->integer('sort')->default(0);
            $table->unique(['plan_id', 'location_id']);
            $table->timestampsTz();
        });

        Schema::create('capacity_pools', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('location_id')->constrained('locations')->restrictOnDelete();
            $table->string('resource', 60); // vcpu, ram_gb, nvme_gb, ipv4, gpu:<model-slug>, …
            $table->string('label', 120);
            $table->integer('total_units');
            $table->integer('reserved_units')->default(0); // held back for operations or failover
            $table->enum('source', ['manual', 'provider'])->default('manual');
            $table->string('notes', 500)->nullable();
            $table->timestampTz('verified_at')->nullable(); // when staff last confirmed the figure
            $table->foreignUlid('updated_by')->nullable()->constrained('staff_users')->nullOnDelete();
            $table->unique(['location_id', 'resource']);
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE capacity_pools ADD CONSTRAINT capacity_pools_units CHECK (total_units >= 0 AND reserved_units >= 0 AND reserved_units <= total_units)');

        Schema::create('plan_resource_requirements', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('plan_id')->constrained('plans')->cascadeOnDelete();
            $table->string('resource', 60);
            $table->integer('units');
            $table->unique(['plan_id', 'resource']);
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE plan_resource_requirements ADD CONSTRAINT plan_resource_requirements_units CHECK (units > 0)');

        Schema::create('organization_price_overrides', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignUlid('plan_id')->constrained('plans')->cascadeOnDelete();
            $table->string('cycle', 20);
            $table->currencyCode('currency');
            $table->money('amount');
            $table->money('setup_fee')->default('0');
            $table->timestampTz('starts_at');
            $table->timestampTz('ends_at')->nullable();
            $table->string('note', 300)->nullable();
            $table->foreignUlid('created_by')->nullable()->constrained('staff_users')->nullOnDelete();
            $table->timestampsTz();
            $table->index(['organization_id', 'plan_id']);
        });
        DB::statement('ALTER TABLE organization_price_overrides ADD CONSTRAINT org_price_overrides_amounts CHECK (amount >= 0 AND setup_fee >= 0)');
        DB::statement('ALTER TABLE organization_price_overrides ADD CONSTRAINT org_price_overrides_window CHECK (ends_at IS NULL OR ends_at > starts_at)');
        DB::statement('ALTER TABLE organization_price_overrides ADD CONSTRAINT org_price_overrides_cycle_fk FOREIGN KEY (cycle) REFERENCES billing_cycles(code) ON UPDATE CASCADE ON DELETE RESTRICT');

        Schema::create('quote_requests', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('number', 30)->unique();
            $table->foreignUlid('organization_id')->nullable()->constrained('organizations')->nullOnDelete();
            $table->foreignUlid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('contact_name', 120);
            $table->string('contact_email', 254);
            $table->string('company', 160)->nullable();
            $table->string('phone', 40)->nullable();
            $table->foreignUlid('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->foreignUlid('plan_id')->nullable()->constrained('plans')->nullOnDelete();
            $table->jsonb('configuration')->nullable();
            $table->text('requirements');
            $table->currencyCode('currency');
            $table->enum('status', ['new', 'reviewing', 'quoted', 'accepted', 'declined', 'expired', 'withdrawn'])->default('new');
            $table->money('quoted_setup')->nullable();
            $table->money('quoted_recurring')->nullable();
            $table->string('quoted_cycle', 20)->nullable();
            $table->text('quoted_terms')->nullable();
            $table->timestampTz('valid_until')->nullable();
            $table->foreignUlid('quoted_by')->nullable()->constrained('staff_users')->nullOnDelete();
            $table->timestampTz('quoted_at')->nullable();
            $table->timestampTz('responded_at')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestampsTz();
            $table->index(['status', 'created_at']);
        });
        DB::statement("ALTER TABLE quote_requests ADD CONSTRAINT quote_requests_quoted_complete CHECK (status NOT IN ('quoted','accepted') OR (quoted_recurring IS NOT NULL AND quoted_cycle IS NOT NULL AND valid_until IS NOT NULL))");
        DB::statement('ALTER TABLE quote_requests ADD CONSTRAINT quote_requests_amounts CHECK ((quoted_setup IS NULL OR quoted_setup >= 0) AND (quoted_recurring IS NULL OR quoted_recurring >= 0))');
    }

    public function down(): void
    {
        Schema::dropIfExists('quote_requests');
        Schema::dropIfExists('organization_price_overrides');
        Schema::dropIfExists('plan_resource_requirements');
        Schema::dropIfExists('capacity_pools');
        Schema::dropIfExists('plan_locations');
        Schema::table('tax_rates', fn (Blueprint $t) => $t->dropColumn(['tax_class', 'priority']));
        DB::statement('ALTER TABLE coupons DROP CONSTRAINT IF EXISTS coupons_code_matches_kind');
        DB::statement('ALTER TABLE coupons DROP CONSTRAINT IF EXISTS coupons_window');
        DB::statement('ALTER TABLE coupons DROP CONSTRAINT IF EXISTS coupons_recurring_cycles_positive');
        Schema::table('coupons', fn (Blueprint $t) => $t->dropColumn(['name', 'description', 'kind', 'stackable', 'priority', 'new_customers_only', 'min_term_months', 'recurring_cycles', 'countries', 'applies_to_setup']));
        DB::statement('DELETE FROM coupons WHERE code IS NULL');
        DB::statement('ALTER TABLE coupons ALTER COLUMN code SET NOT NULL');
        Schema::dropIfExists('addon_prices');
        Schema::dropIfExists('addon_product');
        Schema::dropIfExists('addons');
        DB::statement('ALTER TABLE option_prices DROP CONSTRAINT IF EXISTS option_prices_setup_fee_non_negative');
        Schema::table('option_prices', fn (Blueprint $t) => $t->dropColumn('setup_fee'));
        Schema::table('configurable_option_values', fn (Blueprint $t) => $t->dropColumn(['is_default', 'active', 'metadata']));
        DB::statement('ALTER TABLE configurable_options DROP CONSTRAINT IF EXISTS configurable_options_quantity_range');
        DB::statement('ALTER TABLE configurable_options DROP CONSTRAINT IF EXISTS configurable_options_step_positive');
        Schema::table('configurable_options', fn (Blueprint $t) => $t->dropColumn(['description', 'unit', 'min_quantity', 'max_quantity', 'step', 'plan_ids', 'active']));
        DB::statement('DROP INDEX IF EXISTS plan_prices_unique_window');
        Schema::table('plan_prices', function (Blueprint $t) {
            $t->dropConstrainedForeignId('pricing_region_id');
            $t->dropColumn('label');
        });
        Schema::table('plan_prices', fn (Blueprint $t) => $t->unique(['plan_id', 'cycle', 'currency', 'effective_from']));
        Schema::dropIfExists('pricing_regions');
        DB::statement('ALTER TABLE plan_prices DROP CONSTRAINT IF EXISTS plan_prices_cycle_fk');
        DB::statement('ALTER TABLE option_prices DROP CONSTRAINT IF EXISTS option_prices_cycle_fk');
        Schema::dropIfExists('billing_cycles');
        Schema::dropIfExists('plan_attribute_values');
        Schema::dropIfExists('catalog_attributes');
        Schema::table('plans', fn (Blueprint $t) => $t->dropColumn(['visibility', 'description']));
        Schema::table('products', fn (Blueprint $t) => $t->dropColumn(['attribute_set', 'visibility', 'requires_location', 'quote_only', 'tax_class', 'search_keywords']));
        Schema::table('product_groups', fn (Blueprint $t) => $t->dropColumn(['summary', 'icon']));
    }
};

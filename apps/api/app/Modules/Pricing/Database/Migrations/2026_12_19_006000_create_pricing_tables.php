<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Pricing module schema. Generated from tools/schema/spec.py for the initial release; from now on this
 * file is immutable once deployed. Change the schema with a new migration (docs/database/migrations.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        // ExchangeRate
        Schema::create('exchange_rates', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->currencyCode('base_currency');
            $table->currencyCode('quote_currency');
            $table->decimal('rate', 18, 8);
            $table->string('source', 64);
            $table->timestampTz('fetched_at');
            $table->unique(['base_currency', 'quote_currency', 'fetched_at']);
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE exchange_rates ADD CONSTRAINT exchange_rates_check_1 CHECK (rate > 0)');
        DB::statement('ALTER TABLE exchange_rates ADD CONSTRAINT exchange_rates_check_2 CHECK (base_currency <> quote_currency)');

        // PlanPrice
        Schema::create('plan_prices', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('plan_id')->constrained('plans')->restrictOnDelete();
            $table->enum('cycle', ['hourly', 'monthly', 'quarterly', 'semiannual', 'annual', 'biennial', 'triennial']);
            $table->currencyCode('currency');
            $table->money('amount');
            $table->money('setup_fee')->default('0');
            $table->money('regular_amount')->nullable();
            $table->timestampTz('effective_from');
            $table->timestampTz('effective_to')->nullable();
            $table->unique(['plan_id', 'cycle', 'currency', 'effective_from']);
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE plan_prices ADD CONSTRAINT plan_prices_amount_non_negative CHECK ("amount" >= 0)');
        DB::statement('ALTER TABLE plan_prices ADD CONSTRAINT plan_prices_setup_fee_non_negative CHECK ("setup_fee" >= 0)');
        DB::statement('ALTER TABLE plan_prices ADD CONSTRAINT plan_prices_regular_amount_non_negative CHECK ("regular_amount" >= 0)');
        DB::statement('ALTER TABLE plan_prices ADD CONSTRAINT plan_prices_check_1 CHECK (effective_to IS NULL OR effective_to > effective_from)');
        DB::statement('ALTER TABLE plan_prices ADD CONSTRAINT plan_prices_check_2 CHECK (regular_amount IS NULL OR regular_amount >= amount)');

        // OptionPrice
        Schema::create('option_prices', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('configurable_option_value_id')->constrained('configurable_option_values')->cascadeOnDelete();
            $table->enum('cycle', ['hourly', 'monthly', 'quarterly', 'semiannual', 'annual', 'biennial', 'triennial']);
            $table->currencyCode('currency');
            $table->money('amount');
            $table->unique(['configurable_option_value_id', 'cycle', 'currency']);
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE option_prices ADD CONSTRAINT option_prices_amount_non_negative CHECK ("amount" >= 0)');

        // TaxRate
        Schema::create('tax_rates', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->countryCode('country_code');
            $table->string('region', 120)->nullable();
            $table->string('name', 120);
            $table->decimal('rate_percent', 7, 4);
            $table->boolean('inclusive')->default(false);
            $table->jsonb('applies_to')->nullable();
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->boolean('active')->default(true);
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE tax_rates ADD CONSTRAINT tax_rates_check_1 CHECK (rate_percent >= 0 AND rate_percent <= 100)');

        // Coupon
        Schema::create('coupons', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('code', 320)->unique();
            $table->enum('type', ['percent', 'fixed']);
            $table->decimal('value', 19, 4);
            $table->currencyCode('currency')->nullable();
            $table->jsonb('applies_to')->nullable();
            $table->boolean('first_cycle_only')->default(true);
            $table->integer('max_redemptions')->nullable();
            $table->integer('per_customer_limit')->nullable();
            $table->timestampTz('starts_at')->nullable();
            $table->timestampTz('ends_at')->nullable();
            $table->boolean('active')->default(true);
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE coupons ALTER COLUMN "code" TYPE citext');
        DB::statement('ALTER TABLE coupons ADD CONSTRAINT coupons_check_1 CHECK (value > 0)');
        DB::statement('ALTER TABLE coupons ADD CONSTRAINT coupons_check_2 CHECK (type <> \'percent\' OR value <= 100)');
        DB::statement('ALTER TABLE coupons ADD CONSTRAINT coupons_check_3 CHECK (type <> \'fixed\' OR currency IS NOT NULL)');
    }

    public function down(): void
    {
        Schema::dropIfExists('coupons');
        Schema::dropIfExists('tax_rates');
        Schema::dropIfExists('option_prices');
        Schema::dropIfExists('plan_prices');
        Schema::dropIfExists('exchange_rates');
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Orders module schema. Generated from tools/schema/spec.py for the initial release; from now on this
 * file is immutable once deployed. Change the schema with a new migration (docs/database/migrations.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        // Cart
        Schema::create('carts', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->nullable()->constrained('organizations')->cascadeOnDelete();
            $table->foreignUlid('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->string('session_token_hash', 64)->nullable()->unique();
            $table->currencyCode('currency');
            $table->timestampTz('expires_at');
            $table->timestampsTz();
        });

        // CartItem
        Schema::create('cart_items', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('cart_id')->constrained('carts')->cascadeOnDelete();
            $table->foreignUlid('plan_price_id')->constrained('plan_prices')->restrictOnDelete();
            $table->string('domain', 320)->nullable();
            $table->jsonb('config')->nullable();
            $table->smallInteger('quantity')->default(1);
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE cart_items ALTER COLUMN "domain" TYPE citext');
        DB::statement('ALTER TABLE cart_items ADD CONSTRAINT cart_items_check_1 CHECK (quantity > 0)');

        // Order
        Schema::create('orders', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('number', 32)->unique();
            $table->foreignUlid('organization_id')->constrained('organizations')->restrictOnDelete();
            $table->foreignUlid('placed_by')->constrained('users')->restrictOnDelete();
            $table->enum('status', ['draft', 'awaiting_payment', 'payment_verified', 'fraud_review', 'provisioning', 'provisioning_failed', 'completed', 'cancelled', 'refunded'])->default('draft');
            $table->currencyCode('currency');
            $table->money('subtotal');
            $table->money('discount_total')->default('0');
            $table->money('tax_total')->default('0');
            $table->money('total');
            $table->foreignUlid('coupon_id')->nullable()->constrained('coupons')->restrictOnDelete();
            $table->string('idempotency_key', 120)->unique();
            $table->smallInteger('fraud_score')->nullable();
            $table->ipAddress('ip')->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->timestampTz('placed_at')->nullable();
            $table->index(['organization_id', 'status']);
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE orders ADD CONSTRAINT orders_subtotal_non_negative CHECK ("subtotal" >= 0)');
        DB::statement('ALTER TABLE orders ADD CONSTRAINT orders_discount_total_non_negative CHECK ("discount_total" >= 0)');
        DB::statement('ALTER TABLE orders ADD CONSTRAINT orders_tax_total_non_negative CHECK ("tax_total" >= 0)');
        DB::statement('ALTER TABLE orders ADD CONSTRAINT orders_total_non_negative CHECK ("total" >= 0)');
        DB::statement('ALTER TABLE orders ADD CONSTRAINT orders_check_1 CHECK (total = subtotal - discount_total + tax_total)');
        DB::statement('ALTER TABLE orders ADD CONSTRAINT orders_check_2 CHECK (fraud_score IS NULL OR fraud_score BETWEEN 0 AND 100)');

        // OrderItem
        Schema::create('order_items', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignUlid('plan_price_id')->constrained('plan_prices')->restrictOnDelete();
            $table->foreignUlid('service_id')->nullable()->constrained('services')->restrictOnDelete();
            $table->string('description', 300);
            $table->jsonb('config')->nullable();
            $table->smallInteger('quantity')->default(1);
            $table->currencyCode('currency');
            $table->money('unit_amount');
            $table->money('setup_fee')->default('0');
            $table->money('discount')->default('0');
            $table->money('tax')->default('0');
            $table->money('total');
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE order_items ADD CONSTRAINT order_items_unit_amount_non_negative CHECK ("unit_amount" >= 0)');
        DB::statement('ALTER TABLE order_items ADD CONSTRAINT order_items_setup_fee_non_negative CHECK ("setup_fee" >= 0)');
        DB::statement('ALTER TABLE order_items ADD CONSTRAINT order_items_discount_non_negative CHECK ("discount" >= 0)');
        DB::statement('ALTER TABLE order_items ADD CONSTRAINT order_items_tax_non_negative CHECK ("tax" >= 0)');
        DB::statement('ALTER TABLE order_items ADD CONSTRAINT order_items_total_non_negative CHECK ("total" >= 0)');
        DB::statement('ALTER TABLE order_items ADD CONSTRAINT order_items_check_1 CHECK (quantity > 0)');

        // OrderStatusHistory · append-only (UPDATE/DELETE blocked by trigger)
        Schema::create('order_status_history', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('order_id')->constrained('orders')->cascadeOnDelete();
            $table->string('from_status', 32)->nullable();
            $table->string('to_status', 32);
            $table->nullableUlidMorphs('actor');
            $table->text('reason')->nullable();
            $table->timestampsTz();
        });
        DB::statement('SELECT nelsis_make_append_only(\'order_status_history\')');

        // CouponRedemption
        Schema::create('coupon_redemptions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('coupon_id')->constrained('coupons')->restrictOnDelete();
            $table->foreignUlid('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignUlid('organization_id')->constrained('organizations')->restrictOnDelete();
            $table->currencyCode('currency');
            $table->money('amount');
            $table->unique(['coupon_id', 'order_id']);
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE coupon_redemptions ADD CONSTRAINT coupon_redemptions_amount_non_negative CHECK ("amount" >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('coupon_redemptions');
        Schema::dropIfExists('order_status_history');
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('orders');
        Schema::dropIfExists('cart_items');
        Schema::dropIfExists('carts');
    }
};

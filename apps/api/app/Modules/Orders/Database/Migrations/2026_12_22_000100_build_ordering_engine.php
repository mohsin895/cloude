<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Phase 07: cart, checkout and order management.
 *
 *  - Orders follow the commercial lifecycle pending → awaiting_payment → paid → processing → provisioning
 *    → active, with failed, cancelled and refunded. Older statuses are mapped across.
 *  - Carts store configurations, never prices: everything is re-priced by the pricing engine at checkout.
 *  - Payments gain the fields needed to prove verification (method, verifier, review flag).
 */
return new class extends Migration
{
    private const OLD_STATUSES = ['draft', 'awaiting_payment', 'payment_verified', 'fraud_review', 'provisioning', 'provisioning_failed', 'completed', 'cancelled', 'refunded'];

    private const STATUSES = ['pending', 'awaiting_payment', 'paid', 'processing', 'provisioning', 'active', 'failed', 'cancelled', 'refunded'];

    public function up(): void
    {
        Schema::table('carts', function (Blueprint $table) {
            $table->enum('status', ['active', 'converted', 'abandoned'])->default('active');
            $table->string('coupon_code', 64)->nullable();
            $table->countryCode('country')->nullable();
            $table->timestampTz('last_activity_at')->nullable();
            $table->timestampTz('reminded_at')->nullable();
            $table->index(['status', 'last_activity_at']);
        });

        Schema::table('cart_items', function (Blueprint $table) {
            $table->enum('kind', ['service', 'domain_register', 'domain_transfer'])->default('service');
            $table->foreignUlid('plan_id')->nullable()->constrained('plans')->cascadeOnDelete();
            $table->string('cycle', 16)->nullable();
            $table->smallInteger('years')->nullable();
        });
        DB::statement('ALTER TABLE cart_items ALTER COLUMN plan_price_id DROP NOT NULL');
        DB::statement("ALTER TABLE cart_items ADD CONSTRAINT cart_items_kind_shape CHECK (
            (kind = 'service' AND plan_id IS NOT NULL AND cycle IS NOT NULL) OR
            (kind <> 'service' AND domain IS NOT NULL AND years BETWEEN 1 AND 10))");

        // Orders: new lifecycle.
        DB::statement('ALTER TABLE orders DROP CONSTRAINT orders_status_check');
        DB::statement("UPDATE orders SET status = CASE status WHEN 'draft' THEN 'pending' WHEN 'fraud_review' THEN 'pending' WHEN 'payment_verified' THEN 'paid'
            WHEN 'provisioning_failed' THEN 'failed' WHEN 'completed' THEN 'active' ELSE status END");
        DB::statement("ALTER TABLE orders ALTER COLUMN status SET DEFAULT 'pending'");
        DB::statement("ALTER TABLE orders ADD CONSTRAINT orders_status_check CHECK (status IN ('".implode("','", self::STATUSES)."'))");

        Schema::table('orders', function (Blueprint $table) {
            $table->foreignUlid('cart_id')->nullable()->constrained('carts')->nullOnDelete();
            $table->string('coupon_code', 64)->nullable();
            $table->countryCode('country')->nullable();
            $table->jsonb('contact');
            $table->jsonb('company')->nullable();
            $table->jsonb('billing_address');
            $table->string('payment_method', 40)->nullable();
            $table->string('terms_version', 40);
            $table->timestampTz('terms_accepted_at');
            $table->money('renewal_total')->default('0');
            $table->timestampTz('payment_due_at')->nullable();
            $table->timestampTz('paid_at')->nullable();
            $table->timestampTz('activated_at')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->text('cancel_reason')->nullable();
            $table->timestampTz('held_at')->nullable();
            $table->text('hold_reason')->nullable();
            $table->foreignUlid('held_by')->nullable()->constrained('staff_users')->nullOnDelete();
            $table->index(['status', 'payment_due_at']);
        });
        DB::statement('ALTER TABLE orders ADD CONSTRAINT orders_renewal_total_non_negative CHECK ("renewal_total" >= 0)');
        DB::statement('ALTER TABLE orders ADD CONSTRAINT orders_hold_reason CHECK (held_at IS NULL OR hold_reason IS NOT NULL)');
        DB::statement("ALTER TABLE orders ADD CONSTRAINT orders_paid_has_time CHECK (status IN ('pending','awaiting_payment','cancelled') OR paid_at IS NOT NULL)");

        Schema::table('order_items', function (Blueprint $table) {
            $table->enum('kind', ['service', 'domain_register', 'domain_transfer'])->default('service');
            $table->foreignUlid('plan_id')->nullable()->constrained('plans')->restrictOnDelete();
            $table->string('cycle', 16)->nullable();
            $table->smallInteger('years')->nullable();
            $table->string('domain', 320)->nullable();
            $table->foreignUlid('location_id')->nullable()->constrained('locations')->restrictOnDelete();
            $table->jsonb('lines');
            $table->money('renewal_amount')->default('0');
            $table->enum('status', ['pending', 'provisioning', 'active', 'failed', 'cancelled'])->default('pending');
            $table->text('failure_reason')->nullable();
            $table->timestampTz('activated_at')->nullable();
            $table->index(['order_id', 'status']);
        });
        DB::statement('ALTER TABLE order_items ALTER COLUMN plan_price_id DROP NOT NULL');
        DB::statement('ALTER TABLE order_items ALTER COLUMN "domain" TYPE citext');
        DB::statement('ALTER TABLE order_items ADD CONSTRAINT order_items_renewal_non_negative CHECK ("renewal_amount" >= 0)');

        // One service per ordered instance (quantity > 1 creates several).
        Schema::create('order_item_services', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('order_item_id')->constrained('order_items')->cascadeOnDelete();
            $table->foreignUlid('service_id')->unique()->constrained('services')->restrictOnDelete();
            $table->smallInteger('instance')->default(1);
            $table->unique(['order_item_id', 'instance']);
            $table->timestampsTz();
        });

        // Timeline of everything that is not a status change: payments, notes, holds, provisioning.
        Schema::create('order_events', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('order_id')->constrained('orders')->cascadeOnDelete();
            $table->string('type', 48);
            $table->text('message');
            $table->jsonb('data')->nullable();
            $table->boolean('internal')->default(false);
            $table->nullableUlidMorphs('actor');
            $table->index(['order_id', 'created_at']);
            $table->timestampsTz();
        });
        DB::statement('SELECT nelsis_make_append_only(\'order_events\')');

        Schema::table('payment_gateways', function (Blueprint $table) {
            $table->string('description', 300)->nullable();
            $table->text('instructions')->nullable();
            $table->boolean('test_mode')->default(false);
            $table->smallInteger('payment_window_hours')->default(72);
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->foreignUlid('order_id')->nullable()->constrained('orders')->restrictOnDelete();
            $table->foreignUlid('invoice_id')->nullable()->constrained('invoices')->restrictOnDelete();
            $table->string('reference', 40)->nullable()->unique();
            $table->smallInteger('attempt')->default(1);
            // recorded = payments that existed before this phase (imported or demo records).
            $table->enum('verification_method', ['gateway_api', 'webhook', 'staff', 'wallet', 'recorded'])->nullable();
            $table->foreignUlid('verified_by')->nullable()->constrained('staff_users')->restrictOnDelete();
            $table->string('customer_reference', 120)->nullable();
            $table->timestampTz('customer_submitted_at')->nullable();
            $table->boolean('needs_review')->default(false);
            $table->text('review_reason')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->index(['order_id', 'status']);
            $table->index(['needs_review', 'status']);
        });
        DB::statement("UPDATE payments SET verification_method = 'recorded' WHERE status IN ('succeeded','refunded','partially_refunded')");
        DB::statement("ALTER TABLE payments ADD CONSTRAINT payments_verified_how CHECK (status <> 'succeeded' OR verification_method IS NOT NULL)");
        DB::statement("ALTER TABLE payments ADD CONSTRAINT payments_staff_verifier CHECK (verification_method IS DISTINCT FROM 'staff' OR verified_by IS NOT NULL)");
        // At most one live attempt per order.
        DB::statement("CREATE UNIQUE INDEX payments_one_open_attempt ON payments (order_id) WHERE status IN ('initiated','pending') AND order_id IS NOT NULL");

        Schema::table('refunds', function (Blueprint $table) {
            $table->foreignUlid('order_id')->nullable()->constrained('orders')->restrictOnDelete();
            $table->enum('destination', ['original_method', 'wallet'])->default('original_method');
            $table->text('decision_note')->nullable();
        });

        // Development sandbox gateway: plays the part of the payment provider's own records. Rows only
        // exist where the sandbox is enabled (local/testing); production refuses to enable it.
        Schema::create('sandbox_payment_sessions', function (Blueprint $table) {
            $table->string('token', 64)->primary();
            $table->foreignUlid('payment_id')->constrained('payments')->cascadeOnDelete();
            $table->currencyCode('currency');
            $table->money('amount');
            $table->enum('status', ['open', 'approved', 'declined', 'cancelled'])->default('open');
            $table->string('txn_id', 64)->nullable()->unique();
            $table->string('return_url', 500);
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sandbox_payment_sessions');
        Schema::table('refunds', function (Blueprint $table) {
            $table->dropConstrainedForeignId('order_id');
            $table->dropColumn(['destination', 'decision_note']);
        });
        DB::statement('DROP INDEX IF EXISTS payments_one_open_attempt');
        DB::statement('ALTER TABLE payments DROP CONSTRAINT IF EXISTS payments_verified_how');
        DB::statement('ALTER TABLE payments DROP CONSTRAINT IF EXISTS payments_staff_verifier');
        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex(['order_id', 'status']);
            $table->dropIndex(['needs_review', 'status']);
            $table->dropConstrainedForeignId('order_id');
            $table->dropConstrainedForeignId('invoice_id');
            $table->dropConstrainedForeignId('verified_by');
            $table->dropColumn(['reference', 'attempt', 'verification_method', 'customer_reference', 'customer_submitted_at', 'needs_review', 'review_reason', 'expires_at']);
        });
        Schema::table('payment_gateways', function (Blueprint $table) {
            $table->dropColumn(['description', 'instructions', 'test_mode', 'payment_window_hours']);
        });
        Schema::dropIfExists('order_events');
        Schema::dropIfExists('order_item_services');

        DB::statement('ALTER TABLE order_items DROP CONSTRAINT IF EXISTS order_items_renewal_non_negative');
        DB::statement('DELETE FROM order_items WHERE plan_price_id IS NULL');
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropIndex(['order_id', 'status']);
            $table->dropConstrainedForeignId('plan_id');
            $table->dropConstrainedForeignId('location_id');
            $table->dropColumn(['kind', 'cycle', 'years', 'domain', 'lines', 'renewal_amount', 'status', 'failure_reason', 'activated_at']);
        });
        DB::statement('ALTER TABLE order_items ALTER COLUMN plan_price_id SET NOT NULL');

        DB::statement('ALTER TABLE orders DROP CONSTRAINT IF EXISTS orders_renewal_total_non_negative');
        DB::statement('ALTER TABLE orders DROP CONSTRAINT IF EXISTS orders_hold_reason');
        DB::statement('ALTER TABLE orders DROP CONSTRAINT IF EXISTS orders_paid_has_time');
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['status', 'payment_due_at']);
            $table->dropConstrainedForeignId('cart_id');
            $table->dropConstrainedForeignId('held_by');
            $table->dropColumn(['coupon_code', 'country', 'contact', 'company', 'billing_address', 'payment_method', 'terms_version', 'terms_accepted_at', 'renewal_total',
                'payment_due_at', 'paid_at', 'activated_at', 'cancelled_at', 'cancel_reason', 'held_at', 'hold_reason']);
        });
        DB::statement('ALTER TABLE orders DROP CONSTRAINT orders_status_check');
        DB::statement("UPDATE orders SET status = CASE status WHEN 'pending' THEN 'draft' WHEN 'paid' THEN 'payment_verified' WHEN 'processing' THEN 'provisioning'
            WHEN 'failed' THEN 'provisioning_failed' WHEN 'active' THEN 'completed' ELSE status END");
        DB::statement("ALTER TABLE orders ALTER COLUMN status SET DEFAULT 'draft'");
        DB::statement("ALTER TABLE orders ADD CONSTRAINT orders_status_check CHECK (status IN ('".implode("','", self::OLD_STATUSES)."'))");

        DB::statement('ALTER TABLE cart_items DROP CONSTRAINT IF EXISTS cart_items_kind_shape');
        DB::statement('DELETE FROM cart_items WHERE plan_price_id IS NULL');
        Schema::table('cart_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('plan_id');
            $table->dropColumn(['kind', 'cycle', 'years']);
        });
        DB::statement('ALTER TABLE cart_items ALTER COLUMN plan_price_id SET NOT NULL');
        Schema::table('carts', function (Blueprint $table) {
            $table->dropIndex(['status', 'last_activity_at']);
            $table->dropColumn(['status', 'coupon_code', 'country', 'last_activity_at', 'reminded_at']);
        });
    }
};

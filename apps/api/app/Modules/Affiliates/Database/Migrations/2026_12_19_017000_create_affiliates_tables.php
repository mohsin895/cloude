<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Affiliates module schema. Generated from tools/schema/spec.py for the initial release; from now on this
 * file is immutable once deployed. Change the schema with a new migration (docs/database/migrations.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        // Affiliate
        Schema::create('affiliates', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->unique()->constrained('organizations')->restrictOnDelete();
            $table->string('code', 32)->unique();
            $table->enum('status', ['pending', 'active', 'suspended'])->default('pending');
            $table->decimal('commission_rate_percent', 7, 4);
            $table->currencyCode('currency');
            $table->text('payout_details')->nullable();
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE affiliates ADD CONSTRAINT affiliates_check_1 CHECK (commission_rate_percent BETWEEN 0 AND 100)');

        // ReferralClick · append-only (UPDATE/DELETE blocked by trigger)
        Schema::create('referral_clicks', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('affiliate_id')->constrained('affiliates')->cascadeOnDelete();
            $table->string('landing_path', 500)->nullable();
            $table->string('ip_hash', 64);
            $table->string('user_agent', 500)->nullable();
            $table->timestampTz('clicked_at');
        });
        DB::statement('SELECT nelsis_make_append_only(\'referral_clicks\')');

        // Referral
        Schema::create('referrals', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('affiliate_id')->constrained('affiliates')->restrictOnDelete();
            $table->foreignUlid('referred_organization_id')->unique()->constrained('organizations')->restrictOnDelete();
            $table->foreignUlid('first_order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->timestampsTz();
        });

        // AffiliatePayout
        Schema::create('affiliate_payouts', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('affiliate_id')->constrained('affiliates')->restrictOnDelete();
            $table->currencyCode('currency');
            $table->money('amount');
            $table->enum('status', ['requested', 'approved', 'paid', 'rejected'])->default('requested');
            $table->string('reference', 120)->nullable();
            $table->timestampTz('paid_at')->nullable();
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE affiliate_payouts ADD CONSTRAINT affiliate_payouts_amount_non_negative CHECK ("amount" >= 0)');
        DB::statement('ALTER TABLE affiliate_payouts ADD CONSTRAINT affiliate_payouts_check_1 CHECK (amount > 0)');

        // Commission
        Schema::create('commissions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('affiliate_id')->constrained('affiliates')->restrictOnDelete();
            $table->foreignUlid('referral_id')->constrained('referrals')->restrictOnDelete();
            $table->foreignUlid('order_id')->constrained('orders')->restrictOnDelete();
            $table->foreignUlid('invoice_id')->nullable()->constrained('invoices')->restrictOnDelete();
            $table->currencyCode('currency');
            $table->money('amount');
            $table->enum('status', ['pending', 'approved', 'paid', 'reversed'])->default('pending');
            $table->timestampTz('approved_at')->nullable();
            $table->foreignUlid('affiliate_payout_id')->nullable()->constrained('affiliate_payouts')->restrictOnDelete();
            $table->unique(['referral_id', 'order_id']);
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE commissions ADD CONSTRAINT commissions_amount_non_negative CHECK ("amount" >= 0)');
        DB::statement('ALTER TABLE commissions ADD CONSTRAINT commissions_check_1 CHECK (status <> \'paid\' OR affiliate_payout_id IS NOT NULL)');
    }

    public function down(): void
    {
        Schema::dropIfExists('commissions');
        Schema::dropIfExists('affiliate_payouts');
        Schema::dropIfExists('referrals');
        Schema::dropIfExists('referral_clicks');
        Schema::dropIfExists('affiliates');
    }
};

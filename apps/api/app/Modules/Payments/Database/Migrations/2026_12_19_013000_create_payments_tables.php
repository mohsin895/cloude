<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Payments module schema. Generated from tools/schema/spec.py for the initial release; from now on this
 * file is immutable once deployed. Change the schema with a new migration (docs/database/migrations.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        // PaymentGateway
        Schema::create('payment_gateways', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('code', 40)->unique();
            $table->string('name', 120);
            $table->string('driver', 64);
            $table->boolean('enabled')->default(false);
            $table->boolean('supports_refunds')->default(false);
            $table->boolean('supports_tokenization')->default(false);
            $table->jsonb('currencies');
            $table->text('config')->nullable();
            $table->integer('sort')->default(0);
            $table->timestampsTz();
        });

        // Payment
        Schema::create('payments', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained('organizations')->restrictOnDelete();
            $table->foreignUlid('payment_gateway_id')->constrained('payment_gateways')->restrictOnDelete();
            $table->string('gateway_txn_id', 191)->nullable();
            $table->enum('status', ['initiated', 'pending', 'succeeded', 'failed', 'refunded', 'partially_refunded', 'disputed', 'cancelled'])->default('initiated');
            $table->currencyCode('currency');
            $table->money('amount');
            $table->money('fee')->nullable();
            $table->string('method', 64)->nullable();
            $table->string('idempotency_key', 120)->unique();
            $table->jsonb('raw_payload')->nullable();
            $table->timestampTz('verified_at')->nullable();
            $table->text('failure_reason')->nullable();
            $table->foreignUlid('initiated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unique(['payment_gateway_id', 'gateway_txn_id']);
            $table->index(['organization_id', 'status']);
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE payments ADD CONSTRAINT payments_amount_non_negative CHECK ("amount" >= 0)');
        DB::statement('ALTER TABLE payments ADD CONSTRAINT payments_fee_non_negative CHECK ("fee" >= 0)');
        DB::statement('ALTER TABLE payments ADD CONSTRAINT payments_check_1 CHECK (amount > 0)');
        DB::statement('ALTER TABLE payments ADD CONSTRAINT payments_check_2 CHECK (status <> \'succeeded\' OR verified_at IS NOT NULL)');

        // PaymentAllocation
        Schema::create('payment_allocations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('payment_id')->constrained('payments')->restrictOnDelete();
            $table->foreignUlid('invoice_id')->constrained('invoices')->restrictOnDelete();
            $table->currencyCode('currency');
            $table->money('amount');
            $table->unique(['payment_id', 'invoice_id']);
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE payment_allocations ADD CONSTRAINT payment_allocations_amount_non_negative CHECK ("amount" >= 0)');
        DB::statement('ALTER TABLE payment_allocations ADD CONSTRAINT payment_allocations_check_1 CHECK (amount > 0)');

        // Refund
        Schema::create('refunds', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('payment_id')->constrained('payments')->restrictOnDelete();
            $table->currencyCode('currency');
            $table->money('amount');
            $table->enum('status', ['requested', 'approved', 'processing', 'succeeded', 'failed', 'rejected'])->default('requested');
            $table->text('reason');
            $table->string('gateway_ref', 191)->nullable();
            $table->nullableUlidMorphs('requested_by');
            $table->foreignUlid('approved_by')->nullable()->constrained('staff_users')->restrictOnDelete();
            $table->timestampTz('approved_at')->nullable();
            $table->timestampTz('processed_at')->nullable();
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE refunds ADD CONSTRAINT refunds_amount_non_negative CHECK ("amount" >= 0)');
        DB::statement('ALTER TABLE refunds ADD CONSTRAINT refunds_check_1 CHECK (amount > 0)');
        DB::statement('ALTER TABLE refunds ADD CONSTRAINT refunds_check_2 CHECK (status NOT IN (\'processing\',\'succeeded\') OR approved_by IS NOT NULL)');

        // GatewayWebhookEvent
        Schema::create('gateway_webhook_events', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('payment_gateway_id')->constrained('payment_gateways')->restrictOnDelete();
            $table->string('event_id', 191);
            $table->boolean('signature_valid');
            $table->jsonb('payload');
            $table->timestampTz('received_at');
            $table->timestampTz('processed_at')->nullable();
            $table->text('processing_error')->nullable();
            $table->unique(['payment_gateway_id', 'event_id']);
            $table->timestampsTz();
        });

        // ReconciliationRun
        Schema::create('reconciliation_runs', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('payment_gateway_id')->constrained('payment_gateways')->restrictOnDelete();
            $table->date('statement_date');
            $table->enum('status', ['running', 'completed', 'failed'])->default('running');
            $table->integer('matched_count')->default(0);
            $table->integer('unmatched_count')->default(0);
            $table->foreignUlid('started_by')->nullable()->constrained('staff_users')->restrictOnDelete();
            $table->unique(['payment_gateway_id', 'statement_date']);
            $table->timestampsTz();
        });

        // ReconciliationItem
        Schema::create('reconciliation_items', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('reconciliation_run_id')->constrained('reconciliation_runs')->cascadeOnDelete();
            $table->foreignUlid('payment_id')->nullable()->constrained('payments')->restrictOnDelete();
            $table->string('gateway_txn_id', 191);
            $table->currencyCode('currency');
            $table->money('amount');
            $table->enum('result', ['matched', 'missing_local', 'missing_gateway', 'amount_mismatch']);
            $table->timestampTz('resolved_at')->nullable();
            $table->foreignUlid('resolved_by')->nullable()->constrained('staff_users')->restrictOnDelete();
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE reconciliation_items ADD CONSTRAINT reconciliation_items_amount_non_negative CHECK ("amount" >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('reconciliation_items');
        Schema::dropIfExists('reconciliation_runs');
        Schema::dropIfExists('gateway_webhook_events');
        Schema::dropIfExists('refunds');
        Schema::dropIfExists('payment_allocations');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('payment_gateways');
    }
};

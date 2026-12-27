<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/* Phase 16: management ERP. Approval workflows (four-eyes), custom quotations, enterprise accounts, multi-company grouping,
   reseller accounts, and a log of report exports. Settings reuse the existing `settings` table. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('approval_policies', function (Blueprint $table) {
            $table->string('action', 40)->primary();
            $table->string('label', 120);
            $table->boolean('enabled')->default(true);
            $table->string('approver_permission', 60);          // the permission the approver needs
            $table->decimal('threshold_amount', 19, 4)->nullable(); // at or above this amount approval is required; null = always
            $table->char('threshold_currency', 3)->nullable();
            $table->unsignedSmallInteger('expires_hours')->default(72);
            $table->timestampsTz();
        });

        Schema::create('approval_requests', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('action', 40);
            $table->string('status', 12)->default('pending');   // pending, approved, rejected, executed, failed, expired, cancelled
            $table->string('subject_type', 40)->nullable();
            $table->string('subject_id', 26)->nullable();
            $table->foreignUlid('organization_id')->nullable()->constrained('organizations')->nullOnDelete();
            $table->string('summary', 300);
            $table->jsonb('payload');
            $table->decimal('amount', 19, 4)->nullable();
            $table->char('currency', 3)->nullable();
            $table->foreignUlid('requested_by')->constrained('staff_users');
            $table->foreignUlid('decided_by')->nullable()->constrained('staff_users');
            $table->text('decision_note')->nullable();
            $table->timestampTz('decided_at')->nullable();
            $table->timestampTz('executed_at')->nullable();
            $table->jsonb('result')->nullable();
            $table->string('error', 300)->nullable();
            $table->timestampTz('expires_at');
            $table->timestampsTz();
            $table->index(['status', 'created_at']);
        });
        DB::statement("ALTER TABLE approval_requests ADD CONSTRAINT approval_requests_status_check CHECK (status IN ('pending','approved','rejected','executed','failed','expired','cancelled'))");
        // Four-eyes: nobody decides their own request, and nothing is executed without a decision.
        DB::statement('ALTER TABLE approval_requests ADD CONSTRAINT approval_requests_four_eyes CHECK (decided_by IS NULL OR decided_by <> requested_by)');
        DB::statement("ALTER TABLE approval_requests ADD CONSTRAINT approval_requests_executed_needs_decision CHECK (status NOT IN ('approved','executed') OR (decided_by IS NOT NULL AND decided_at IS NOT NULL))");

        Schema::create('quotations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('number', 24)->unique();
            $table->foreignUlid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignUlid('quote_request_id')->nullable()->constrained('quote_requests')->nullOnDelete();
            $table->string('title', 200);
            $table->char('currency', 3);
            $table->string('status', 20)->default('draft');   // draft, pending_approval, approved, sent, accepted, declined, expired, invoiced, cancelled
            $table->date('valid_until')->nullable();
            $table->text('terms')->nullable();
            $table->text('internal_notes')->nullable();
            $table->decimal('subtotal', 19, 4)->default(0);
            $table->decimal('discount_total', 19, 4)->default(0);
            $table->decimal('total', 19, 4)->default(0);
            $table->foreignUlid('created_by')->constrained('staff_users');
            $table->foreignUlid('approval_request_id')->nullable()->constrained('approval_requests')->nullOnDelete();
            $table->foreignUlid('invoice_id')->nullable()->constrained('invoices')->nullOnDelete();
            $table->timestampTz('sent_at')->nullable();
            $table->timestampTz('responded_at')->nullable();
            $table->timestampsTz();
            $table->index(['organization_id', 'status']);
        });
        DB::statement("ALTER TABLE quotations ADD CONSTRAINT quotations_status_check CHECK (status IN ('draft','pending_approval','approved','sent','accepted','declined','expired','invoiced','cancelled'))");

        Schema::create('quotation_lines', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('quotation_id')->constrained('quotations')->cascadeOnDelete();
            $table->unsignedSmallInteger('sort')->default(0);
            $table->string('description', 300);
            $table->foreignUlid('plan_id')->nullable()->constrained('plans')->nullOnDelete();
            $table->decimal('quantity', 12, 2);
            $table->decimal('unit_amount', 19, 4);
            $table->decimal('discount_percent', 5, 2)->default(0);
            $table->decimal('line_total', 19, 4);
            $table->timestampsTz();
        });

        Schema::create('enterprise_accounts', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->unique()->constrained('organizations')->cascadeOnDelete();
            $table->string('tier', 20)->default('enterprise');
            $table->string('status', 12)->default('active');  // prospect, active, churned
            $table->foreignUlid('account_manager_id')->nullable()->constrained('staff_users')->nullOnDelete();
            $table->date('contract_start')->nullable();
            $table->date('contract_end')->nullable();
            $table->decimal('committed_monthly', 19, 4)->nullable();
            $table->char('currency', 3)->nullable();
            $table->unsignedSmallInteger('payment_terms_days')->nullable();
            $table->text('notes')->nullable();
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE enterprise_accounts ADD CONSTRAINT enterprise_status_check CHECK (status IN ('prospect','active','churned'))");

        Schema::create('reseller_accounts', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->unique()->constrained('organizations')->cascadeOnDelete();
            $table->string('tier', 20)->default('standard');
            $table->string('status', 12)->default('pending');  // pending, active, suspended
            $table->decimal('discount_percent', 5, 2)->default(0);
            $table->text('notes')->nullable();
            $table->timestampTz('discount_applied_at')->nullable();
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE reseller_accounts ADD CONSTRAINT reseller_status_check CHECK (status IN ('pending','active','suspended'))");

        Schema::create('reseller_customers', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('reseller_account_id')->constrained('reseller_accounts')->cascadeOnDelete();
            $table->foreignUlid('organization_id')->unique()->constrained('organizations')->cascadeOnDelete();
            $table->timestampsTz();
        });

        Schema::table('organizations', function (Blueprint $table) {
            $table->foreignUlid('parent_id')->nullable()->constrained('organizations')->nullOnDelete();
            $table->jsonb('tags')->default('[]');
        });
        DB::statement('ALTER TABLE organizations ADD CONSTRAINT organizations_not_own_parent CHECK (parent_id IS NULL OR parent_id <> id)');

        Schema::create('report_exports', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('report', 40);
            $table->string('format', 8);
            $table->jsonb('filters');
            $table->unsignedInteger('row_count');
            $table->foreignUlid('staff_user_id')->constrained('staff_users');
            $table->timestampsTz();
            $table->index(['report', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_exports');
        DB::statement('ALTER TABLE organizations DROP CONSTRAINT IF EXISTS organizations_not_own_parent');
        Schema::table('organizations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('parent_id');
            $table->dropColumn('tags');
        });
        Schema::dropIfExists('reseller_customers');
        Schema::dropIfExists('reseller_accounts');
        Schema::dropIfExists('enterprise_accounts');
        Schema::dropIfExists('quotation_lines');
        Schema::dropIfExists('quotations');
        Schema::dropIfExists('approval_requests');
        Schema::dropIfExists('approval_policies');
    }
};

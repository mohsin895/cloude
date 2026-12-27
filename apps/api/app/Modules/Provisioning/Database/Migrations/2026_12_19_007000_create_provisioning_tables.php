<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Provisioning module schema. Generated from tools/schema/spec.py for the initial release; from now on this
 * file is immutable once deployed. Change the schema with a new migration (docs/database/migrations.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        // PlanProviderMapping
        Schema::create('plan_provider_mappings', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('plan_id')->constrained('plans')->cascadeOnDelete();
            $table->foreignUlid('provider_account_id')->constrained('provider_accounts')->restrictOnDelete();
            $table->foreignUlid('location_id')->nullable()->constrained('locations')->restrictOnDelete();
            $table->string('upstream_ref', 120);
            $table->smallInteger('priority')->default(100);
            $table->boolean('active')->default(true);
            $table->unique(['plan_id', 'provider_account_id', 'location_id']);
            $table->timestampsTz();
        });

        // Service
        Schema::create('services', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained('organizations')->restrictOnDelete();
            $table->foreignUlid('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignUlid('plan_id')->constrained('plans')->restrictOnDelete();
            $table->foreignUlid('provider_account_id')->nullable()->constrained('provider_accounts')->restrictOnDelete();
            $table->foreignUlid('location_id')->nullable()->constrained('locations')->restrictOnDelete();
            $table->enum('status', ['pending', 'provisioning', 'active', 'suspended', 'terminated', 'cancelled', 'failed'])->default('pending');
            $table->enum('suspension_reason', ['overdue', 'abuse', 'customer_request', 'admin'])->nullable();
            $table->string('provider_ref', 191)->nullable();
            $table->string('label', 160)->nullable();
            $table->timestampTz('activated_at')->nullable();
            $table->timestampTz('suspended_at')->nullable();
            $table->timestampTz('terminated_at')->nullable();
            $table->timestampTz('cancel_requested_at')->nullable();
            $table->index(['organization_id', 'status']);
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE services ADD CONSTRAINT services_check_1 CHECK (status <> \'suspended\' OR suspension_reason IS NOT NULL)');

        // ProvisioningJob
        Schema::create('provisioning_jobs', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('service_id')->constrained('services')->restrictOnDelete();
            $table->enum('action', ['create', 'suspend', 'unsuspend', 'terminate', 'reinstall', 'resize', 'power', 'sync']);
            $table->enum('status', ['queued', 'running', 'succeeded', 'failed', 'retrying', 'dead'])->default('queued');
            $table->smallInteger('attempts')->default(0);
            $table->string('idempotency_key', 120)->unique();
            $table->jsonb('request')->nullable();
            $table->jsonb('response')->nullable();
            $table->text('error')->nullable();
            $table->nullableUlidMorphs('requested_by');
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->index(['status']);
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('provisioning_jobs');
        Schema::dropIfExists('services');
        Schema::dropIfExists('plan_provider_mappings');
    }
};

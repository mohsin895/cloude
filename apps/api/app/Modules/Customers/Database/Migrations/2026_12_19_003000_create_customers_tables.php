<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Customers module schema. Generated from tools/schema/spec.py for the initial release; from now on this
 * file is immutable once deployed. Change the schema with a new migration (docs/database/migrations.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        // CustomerProfile
        Schema::create('customer_profiles', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->timestampTz('phone_verified_at')->nullable();
            $table->boolean('marketing_consent')->default(false);
            $table->timestampTz('marketing_consent_at')->nullable();
            $table->string('signup_source', 64)->nullable();
            $table->jsonb('signup_utm')->nullable();
            $table->timestampsTz();
        });

        // Address
        Schema::create('addresses', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->enum('type', ['billing', 'registrant', 'technical'])->default('billing');
            $table->string('line1', 200);
            $table->string('line2', 200)->nullable();
            $table->string('city', 120);
            $table->string('region', 120)->nullable();
            $table->string('postal_code', 20)->nullable();
            $table->countryCode('country_code');
            $table->boolean('is_default')->default(false);
            $table->timestampsTz();
        });

        // KycSubmission
        Schema::create('kyc_submissions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained('organizations')->restrictOnDelete();
            $table->foreignUlid('submitted_by')->constrained('users')->restrictOnDelete();
            $table->enum('document_type', ['national_id', 'passport', 'trade_license', 'incorporation', 'other']);
            $table->string('document_path', 500);
            $table->enum('status', ['pending', 'approved', 'rejected'])->default('pending');
            $table->foreignUlid('reviewed_by')->nullable()->constrained('staff_users')->nullOnDelete();
            $table->timestampTz('reviewed_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestampsTz();
        });

        // CustomerNote
        Schema::create('customer_notes', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignUlid('author_id')->constrained('staff_users')->restrictOnDelete();
            $table->text('body');
            $table->boolean('pinned')->default(false);
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_notes');
        Schema::dropIfExists('kyc_submissions');
        Schema::dropIfExists('addresses');
        Schema::dropIfExists('customer_profiles');
    }
};

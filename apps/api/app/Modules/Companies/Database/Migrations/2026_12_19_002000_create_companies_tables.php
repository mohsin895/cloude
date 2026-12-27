<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Companies module schema. Generated from tools/schema/spec.py for the initial release; from now on this
 * file is immutable once deployed. Change the schema with a new migration (docs/database/migrations.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        // Organization
        Schema::create('organizations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('name', 160);
            $table->string('legal_name', 200)->nullable();
            $table->string('slug', 80)->unique();
            $table->string('tax_id', 64)->nullable();
            $table->countryCode('country_code')->nullable();
            $table->currencyCode('default_currency');
            $table->string('timezone', 64)->nullable();
            $table->enum('status', ['active', 'suspended', 'closed'])->default('active');
            $table->enum('kyc_status', ['not_required', 'pending', 'verified', 'rejected'])->default('not_required');
            $table->money('credit_limit')->default('0');
            $table->foreignUlid('owner_id')->constrained('users')->restrictOnDelete();
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE organizations ADD CONSTRAINT organizations_credit_limit_non_negative CHECK ("credit_limit" >= 0)');

        // OrganizationMember
        Schema::create('organization_members', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUlid('role_id')->constrained('roles')->restrictOnDelete();
            $table->foreignUlid('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unique(['organization_id', 'user_id']);
            $table->timestampsTz();
        });

        // OrganizationInvitation
        Schema::create('organization_invitations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('email', 320);
            $table->foreignUlid('role_id')->constrained('roles')->restrictOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->timestampTz('expires_at');
            $table->timestampTz('accepted_at')->nullable();
            $table->foreignUlid('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE organization_invitations ALTER COLUMN "email" TYPE citext');
    }

    public function down(): void
    {
        Schema::dropIfExists('organization_invitations');
        Schema::dropIfExists('organization_members');
        Schema::dropIfExists('organizations');
    }
};

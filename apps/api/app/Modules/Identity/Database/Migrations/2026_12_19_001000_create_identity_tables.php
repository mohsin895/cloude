<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Identity module schema. Generated from tools/schema/spec.py for the initial release; from now on this
 * file is immutable once deployed. Change the schema with a new migration (docs/database/migrations.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        // User
        Schema::create('users', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('name', 120);
            $table->string('email', 320)->unique();
            $table->timestampTz('email_verified_at')->nullable();
            $table->string('password');
            $table->string('phone', 32)->nullable();
            $table->countryCode('country_code')->nullable();
            $table->string('locale', 10)->default('en');
            $table->string('timezone', 64)->nullable();
            $table->enum('status', ['active', 'suspended', 'closed'])->default('active');
            $table->text('mfa_secret')->nullable();
            $table->timestampTz('mfa_enabled_at')->nullable();
            $table->timestampTz('last_login_at')->nullable();
            $table->ipAddress('last_login_ip')->nullable();
            $table->string('remember_token', 100)->nullable();
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE users ALTER COLUMN "email" TYPE citext');

        // StaffUser
        Schema::create('staff_users', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('name', 120);
            $table->string('email', 320)->unique();
            $table->string('password');
            $table->enum('status', ['active', 'suspended'])->default('active');
            $table->text('mfa_secret')->nullable();
            $table->timestampTz('mfa_enabled_at')->nullable();
            $table->string('timezone', 64)->nullable();
            $table->timestampTz('last_login_at')->nullable();
            $table->ipAddress('last_login_ip')->nullable();
            $table->string('remember_token', 100)->nullable();
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE staff_users ALTER COLUMN "email" TYPE citext');

        // Role
        Schema::create('roles', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->enum('guard', ['customer', 'staff']);
            $table->string('slug', 64);
            $table->string('name', 120);
            $table->text('description')->nullable();
            $table->boolean('is_system')->default(false);
            $table->unique(['guard', 'slug']);
            $table->timestampsTz();
        });

        // Permission
        Schema::create('permissions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('name', 120)->unique();
            $table->string('module', 40);
            $table->text('description')->nullable();
            $table->timestampsTz();
        });

        // pivot
        Schema::create('permission_role', function (Blueprint $table) {
            $table->foreignUlid('role_id')->constrained('roles')->cascadeOnDelete();
            $table->foreignUlid('permission_id')->constrained('permissions')->cascadeOnDelete();
            $table->primary(['role_id', 'permission_id']);
        });

        // pivot
        Schema::create('staff_role', function (Blueprint $table) {
            $table->foreignUlid('staff_user_id')->constrained('staff_users')->cascadeOnDelete();
            $table->foreignUlid('role_id')->constrained('roles')->restrictOnDelete();
            $table->primary(['staff_user_id', 'role_id']);
            $table->timestampsTz();
        });

        // MfaRecoveryCode
        Schema::create('mfa_recovery_codes', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->ulidMorphs('owner');
            $table->string('code_hash', 255);
            $table->timestampTz('used_at')->nullable();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mfa_recovery_codes');
        Schema::dropIfExists('staff_role');
        Schema::dropIfExists('permission_role');
        Schema::dropIfExists('permissions');
        Schema::dropIfExists('roles');
        Schema::dropIfExists('staff_users');
        Schema::dropIfExists('users');
    }
};

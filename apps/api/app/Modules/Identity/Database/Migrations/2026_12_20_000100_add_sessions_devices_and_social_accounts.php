<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Phase 04 — identity and access management:
 *  - lockout and password state on users and staff_users; staff IP allowlists
 *  - user_devices: browsers/apps a principal signs in from (device id cookie, hashed), MFA trust
 *  - personal_access_tokens become sessions: device, IP, user agent, auth method, organisation scope
 *  - social_accounts: linked OAuth identities (optional social login)
 * Additive only (expand step): previous code keeps working against this schema.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['users', 'staff_users'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->boolean('has_password')->default(true);
                $t->timestampTz('password_changed_at')->nullable();
                $t->timestampTz('locked_until')->nullable();
                $t->timestampTz('failures_reset_at')->nullable();
            });
        }
        Schema::table('staff_users', function (Blueprint $t) {
            // CIDR allowlist for this staff member (in addition to the global STAFF_ALLOWED_IPS). Null = no extra rule.
            $t->jsonb('allowed_ips')->nullable();
        });

        Schema::create('user_devices', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->ulidMorphs('owner');
            $t->char('device_hash', 64);
            $t->string('label', 120);
            $t->string('browser', 60)->nullable();
            $t->string('platform', 60)->nullable();
            $t->timestampTz('first_seen_at');
            $t->timestampTz('last_seen_at');
            $t->ipAddress('last_ip')->nullable();
            $t->timestampTz('trusted_until')->nullable();
            $t->timestampTz('revoked_at')->nullable();
            $t->timestampsTz();
            $t->unique(['owner_type', 'owner_id', 'device_hash']);
        });

        Schema::table('personal_access_tokens', function (Blueprint $t) {
            $t->foreignUlid('user_device_id')->nullable()->constrained('user_devices')->nullOnDelete();
            $t->foreignUlid('organization_id')->nullable()->constrained('organizations')->cascadeOnDelete();
            $t->string('kind', 16)->default('session');
            $t->string('auth_method', 32)->nullable();
            $t->ipAddress('ip_address')->nullable();
            $t->ipAddress('last_ip')->nullable();
            $t->string('user_agent', 500)->nullable();
            $t->boolean('mfa_verified')->default(false);
        });
        DB::statement("ALTER TABLE personal_access_tokens ADD CONSTRAINT personal_access_tokens_kind_check CHECK (kind IN ('session', 'api'))");
        DB::statement("ALTER TABLE personal_access_tokens ADD CONSTRAINT personal_access_tokens_api_scoped CHECK (kind <> 'api' OR organization_id IS NOT NULL)");

        Schema::create('social_accounts', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $t->string('provider', 32);
            $t->string('provider_user_id', 191);
            $t->string('email', 320)->nullable();
            $t->boolean('email_verified')->default(false);
            $t->string('display_name', 160)->nullable();
            $t->timestampTz('last_used_at')->nullable();
            $t->timestampsTz();
            $t->unique(['provider', 'provider_user_id']);
            $t->unique(['user_id', 'provider']);
        });

        Schema::table('ip_blocks', function (Blueprint $t) {
            $t->boolean('automatic')->default(false);
        });
        DB::statement('CREATE INDEX ip_blocks_cidr_gist ON ip_blocks USING gist (cidr inet_ops)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS ip_blocks_cidr_gist');
        Schema::table('ip_blocks', fn (Blueprint $t) => $t->dropColumn('automatic'));
        Schema::dropIfExists('social_accounts');
        DB::statement('ALTER TABLE personal_access_tokens DROP CONSTRAINT IF EXISTS personal_access_tokens_api_scoped');
        DB::statement('ALTER TABLE personal_access_tokens DROP CONSTRAINT IF EXISTS personal_access_tokens_kind_check');
        Schema::table('personal_access_tokens', function (Blueprint $t) {
            $t->dropConstrainedForeignId('user_device_id');
            $t->dropConstrainedForeignId('organization_id');
            $t->dropColumn(['kind', 'auth_method', 'ip_address', 'last_ip', 'user_agent', 'mfa_verified']);
        });
        Schema::dropIfExists('user_devices');
        Schema::table('staff_users', fn (Blueprint $t) => $t->dropColumn('allowed_ips'));
        foreach (['users', 'staff_users'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn(['has_password', 'password_changed_at', 'locked_until', 'failures_reset_at']));
        }
    }
};

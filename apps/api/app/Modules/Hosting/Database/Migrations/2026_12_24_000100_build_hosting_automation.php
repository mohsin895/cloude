<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Phase 09: control panel automation.
 *  - hosting_servers: cPanel/WHM, Plesk and DirectAdmin servers with encrypted credentials and the
 *    result of the last real connection test (a server provisions only after a test passed).
 *  - hosting_packages: which panel package a catalogue plan maps to, with its resource limits.
 *  - hosting_accounts: extended with the server, panel state and reseller ownership. Status is what the
 *    panel last confirmed, never what we hoped.
 *  - hosting_operations: every call that changes something at a panel is a queued, retried, idempotent
 *    operation; hosting_operation_logs keeps one redacted row per HTTP attempt (append-only).
 *  - hosting_webhook_events: signed notifications from panel hook scripts (deduplicated by event id).
 *  - hosting_migrations: staff-run moves of an account between servers, step by step.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hosting_servers', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('name', 120);
            $table->enum('panel', ['cpanel', 'plesk', 'directadmin']);
            $table->string('hostname', 253);
            $table->integer('port');
            $table->string('username', 64);
            $table->text('credentials'); // encrypted: API token / key / password
            $table->boolean('verify_tls')->default(true);
            $table->foreignUlid('location_id')->nullable()->constrained('locations')->nullOnDelete();
            $table->string('shared_ip', 45)->nullable();
            $table->jsonb('nameservers')->nullable();
            $table->integer('max_accounts')->nullable();
            $table->enum('status', ['pending_test', 'active', 'maintenance', 'disabled', 'error'])->default('pending_test');
            $table->jsonb('panel_info')->nullable(); // version etc. from the last successful test
            $table->timestampTz('last_checked_at')->nullable();
            $table->boolean('last_check_ok')->nullable();
            $table->text('last_check_message')->nullable();
            $table->text('webhook_secret'); // encrypted
            $table->unique(['hostname', 'port']);
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE hosting_servers ADD CONSTRAINT hosting_servers_active_tested CHECK (status <> 'active' OR last_check_ok IS TRUE)");
        DB::statement('ALTER TABLE hosting_servers ADD CONSTRAINT hosting_servers_port CHECK (port BETWEEN 1 AND 65535)');

        Schema::create('hosting_packages', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('plan_id')->constrained('plans')->cascadeOnDelete();
            $table->enum('panel', ['cpanel', 'plesk', 'directadmin']);
            $table->string('package_name', 120); // the package / service plan name configured on the panel
            $table->boolean('reseller')->default(false);
            $table->jsonb('limits'); // disk_mb, bandwidth_mb, databases, ftp_accounts, email_accounts, addon_domains, max_accounts (reseller)
            $table->jsonb('server_ids')->nullable(); // restrict to these servers; null = any active server of the panel in the plan's location
            $table->boolean('active')->default(true);
            $table->unique(['plan_id', 'panel']);
            $table->timestampsTz();
        });

        Schema::table('hosting_accounts', function (Blueprint $table) {
            $table->foreignUlid('organization_id')->nullable()->constrained('organizations')->restrictOnDelete();
            $table->foreignUlid('hosting_server_id')->nullable()->constrained('hosting_servers')->restrictOnDelete();
            $table->foreignUlid('hosting_package_id')->nullable()->constrained('hosting_packages')->nullOnDelete();
            $table->foreignUlid('parent_account_id')->nullable()->constrained('hosting_accounts')->restrictOnDelete();
            $table->string('panel', 16)->nullable();
            $table->enum('status', ['unmanaged', 'pending', 'provisioning', 'active', 'suspended', 'terminated', 'failed', 'migrating'])->default('unmanaged');
            $table->boolean('is_reseller')->default(false);
            $table->string('contact_email', 191)->nullable();
            $table->jsonb('limits')->nullable();
            $table->text('status_message')->nullable();
            $table->timestampTz('panel_confirmed_at')->nullable();
            $table->timestampTz('suspended_at')->nullable();
            $table->timestampTz('terminated_at')->nullable();
        });
        DB::statement('ALTER TABLE hosting_accounts ALTER COLUMN service_id DROP NOT NULL'); // reseller sub-accounts have no service of ours
        DB::statement('ALTER TABLE hosting_accounts ADD CONSTRAINT hosting_accounts_owner CHECK (service_id IS NOT NULL OR parent_account_id IS NOT NULL)');
        DB::statement("ALTER TABLE hosting_accounts ADD CONSTRAINT hosting_accounts_managed CHECK (status = 'unmanaged' OR hosting_server_id IS NOT NULL)");
        DB::statement("CREATE UNIQUE INDEX hosting_accounts_server_username ON hosting_accounts (hosting_server_id, panel_username) WHERE status NOT IN ('terminated', 'failed')");
        // Backfill organisation for existing (demo) rows.
        DB::statement('UPDATE hosting_accounts h SET organization_id = s.organization_id FROM services s WHERE s.id = h.service_id');

        Schema::create('hosting_operations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('hosting_server_id')->constrained('hosting_servers')->restrictOnDelete();
            $table->foreignUlid('hosting_account_id')->nullable()->constrained('hosting_accounts')->restrictOnDelete();
            $table->string('action', 40);
            $table->enum('status', ['queued', 'running', 'succeeded', 'failed', 'retrying', 'dead', 'cancelled'])->default('queued');
            $table->smallInteger('attempts')->default(0);
            $table->smallInteger('max_attempts')->default(5);
            $table->string('idempotency_key', 191)->unique();
            $table->jsonb('params')->nullable();  // non-secret input
            $table->text('secrets')->nullable();  // encrypted input (passwords); wiped when the operation ends
            $table->jsonb('result')->nullable();
            $table->text('error')->nullable();
            $table->string('error_kind', 16)->nullable(); // transient | permanent | config
            $table->timestampTz('next_attempt_at')->nullable();
            $table->nullableUlidMorphs('requested_by');
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->index(['status', 'next_attempt_at']);
            $table->index(['hosting_account_id', 'created_at']);
            $table->timestampsTz();
        });

        Schema::create('hosting_operation_logs', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('hosting_operation_id')->nullable()->constrained('hosting_operations')->restrictOnDelete();
            $table->foreignUlid('hosting_server_id')->constrained('hosting_servers')->restrictOnDelete();
            $table->smallInteger('attempt')->default(0);
            $table->string('method', 8);
            $table->string('url', 500); // credentials and secrets removed
            $table->integer('status_code')->nullable();
            $table->integer('duration_ms');
            $table->text('request_excerpt')->nullable();
            $table->text('response_excerpt')->nullable();
            $table->text('error')->nullable();
            $table->timestampTz('created_at');
            $table->index(['hosting_server_id', 'created_at']);
        });
        DB::statement("SELECT nelsis_make_append_only('hosting_operation_logs')");

        Schema::create('hosting_webhook_events', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('hosting_server_id')->constrained('hosting_servers')->restrictOnDelete();
            $table->string('event_id', 120);
            $table->string('type', 60);
            $table->string('username', 64)->nullable();
            $table->jsonb('payload');
            $table->enum('status', ['received', 'processed', 'ignored', 'failed'])->default('received');
            $table->text('result')->nullable();
            $table->timestampTz('received_at');
            $table->timestampTz('processed_at')->nullable();
            $table->unique(['hosting_server_id', 'event_id']);
            $table->timestampsTz();
        });

        Schema::create('hosting_migrations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('hosting_account_id')->constrained('hosting_accounts')->restrictOnDelete();
            $table->foreignUlid('from_server_id')->constrained('hosting_servers')->restrictOnDelete();
            $table->foreignUlid('to_server_id')->constrained('hosting_servers')->restrictOnDelete();
            $table->foreignUlid('target_account_id')->nullable()->constrained('hosting_accounts')->restrictOnDelete();
            $table->enum('status', ['planned', 'creating_target', 'copying_data', 'switching', 'completed', 'failed', 'cancelled'])->default('planned');
            $table->jsonb('steps');
            $table->foreignUlid('requested_by')->constrained('staff_users')->restrictOnDelete();
            $table->text('notes')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampsTz();
        });
        DB::statement("CREATE UNIQUE INDEX hosting_migrations_one_open ON hosting_migrations (hosting_account_id) WHERE status NOT IN ('completed', 'failed', 'cancelled')");
    }

    public function down(): void
    {
        Schema::dropIfExists('hosting_migrations');
        Schema::dropIfExists('hosting_webhook_events');
        DB::statement('DROP TABLE IF EXISTS hosting_operation_logs');
        Schema::dropIfExists('hosting_operations');
        DB::statement('DROP INDEX IF EXISTS hosting_accounts_server_username');
        DB::statement('ALTER TABLE hosting_accounts DROP CONSTRAINT IF EXISTS hosting_accounts_owner');
        DB::statement('ALTER TABLE hosting_accounts DROP CONSTRAINT IF EXISTS hosting_accounts_managed');
        DB::statement('DELETE FROM hosting_accounts WHERE service_id IS NULL');
        DB::statement('ALTER TABLE hosting_accounts ALTER COLUMN service_id SET NOT NULL');
        Schema::table('hosting_accounts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('organization_id');
            $table->dropConstrainedForeignId('hosting_server_id');
            $table->dropConstrainedForeignId('hosting_package_id');
            $table->dropConstrainedForeignId('parent_account_id');
            $table->dropColumn(['panel', 'status', 'is_reseller', 'contact_email', 'limits', 'status_message', 'panel_confirmed_at', 'suspended_at', 'terminated_at']);
        });
        Schema::dropIfExists('hosting_packages');
        Schema::dropIfExists('hosting_servers');
    }
};

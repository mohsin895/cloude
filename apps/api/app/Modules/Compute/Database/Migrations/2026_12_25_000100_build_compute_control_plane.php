<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Phase 10: the infrastructure control plane (VPS, VDS, GPU and dedicated servers).
 *
 *  - provider_accounts: gains TLS, settings, our own request budget and the provider's rate-limit state.
 *  - servers: a managed server has a provider reference and a lifecycle state. The CHECK below makes it
 *    impossible to store a managed server as active without a provider reference AND a provider
 *    confirmation timestamp, so a failed provisioning can never look like a running server.
 *  - compute_operations: every provider call that changes something. Stored first, idempotent, run by a
 *    queue job, polled while the provider works, retried with backoff. A partial unique index allows one
 *    open exclusive operation per server, which is what serialises reinstall/resize/terminate.
 *  - server_events: append-only audit trail (who asked, from where, which state change).
 *  - compute_operation_logs: append-only, one redacted row per provider HTTP attempt.
 *  - gpu_devices: the physical GPU inventory; allocation locks a free row, so a device is never given to
 *    two servers (unique index + CHECK).
 *  - compute_secrets: one-time root passwords, encrypted, shown once and then erased.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('provider_accounts', function (Blueprint $table) {
            $table->boolean('verify_tls')->default(true);
            $table->jsonb('settings')->nullable();
            $table->boolean('last_check_ok')->nullable();
            $table->smallInteger('requests_per_minute')->default(60);
            $table->timestampTz('rate_limited_until')->nullable();
        });
        DB::statement('ALTER TABLE provider_accounts ADD CONSTRAINT provider_accounts_rpm CHECK (requests_per_minute BETWEEN 1 AND 6000)');

        Schema::table('os_templates', function (Blueprint $table) {
            $table->string('kind', 16)->default('base');
            $table->string('provider_ref', 191)->nullable();
            $table->string('driver_version', 40)->nullable();
            $table->string('cuda_version', 40)->nullable();
            $table->string('gpu_vendor', 60)->nullable();
            $table->smallInteger('min_disk_gb')->nullable();
            $table->integer('sort')->default(0);
        });
        DB::statement("ALTER TABLE os_templates ADD CONSTRAINT os_templates_kind CHECK (kind IN ('base','gpu_driver','app'))");

        Schema::create('compute_profiles', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('plan_id')->constrained('plans')->cascadeOnDelete();
            $table->foreignUlid('provider_account_id')->constrained('provider_accounts')->restrictOnDelete();
            $table->foreignUlid('location_id')->nullable()->constrained('locations')->restrictOnDelete();
            $table->string('kind', 12);
            $table->jsonb('spec');
            $table->boolean('active')->default(true);
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE compute_profiles ADD CONSTRAINT compute_profiles_kind CHECK (kind IN ('vps','vds','dedicated','gpu'))");
        DB::statement("CREATE UNIQUE INDEX compute_profiles_unique ON compute_profiles (plan_id, provider_account_id, COALESCE(location_id, ''))");

        // ---- servers -------------------------------------------------------------------------------
        Schema::table('servers', function (Blueprint $table) {
            $table->foreignUlid('organization_id')->nullable()->constrained('organizations')->restrictOnDelete();
            $table->foreignUlid('provider_account_id')->nullable()->constrained('provider_accounts')->restrictOnDelete();
            $table->foreignUlid('location_id')->nullable()->constrained('locations')->restrictOnDelete();
            $table->foreignUlid('compute_profile_id')->nullable()->constrained('compute_profiles')->restrictOnDelete();
            $table->string('kind', 12)->default('vps');
            $table->boolean('managed')->default(false);
            $table->string('status', 16)->default('active');
            $table->string('previous_status', 16)->nullable();
            $table->string('provider_ref', 191)->nullable();
            $table->string('provider_node', 120)->nullable();
            $table->text('status_message')->nullable();
            $table->timestampTz('confirmed_at')->nullable();
            $table->timestampTz('power_synced_at')->nullable();
            $table->timestampTz('terminated_at')->nullable();
            $table->integer('bandwidth_limit_gb')->nullable();
            $table->jsonb('provider_info')->nullable();
            $table->string('agent_token_hash', 64)->nullable();
            $table->timestampTz('agent_seen_at')->nullable();
        });
        DB::statement("ALTER TABLE servers ADD CONSTRAINT servers_kind CHECK (kind IN ('vps','vds','dedicated','gpu'))");
        DB::statement("ALTER TABLE servers ADD CONSTRAINT servers_status CHECK (status IN ('pending','provisioning','active','rescue','reinstalling','resizing','suspended','terminating','terminated','failed'))");
        DB::statement("ALTER TABLE servers ADD CONSTRAINT servers_managed_confirmed CHECK (NOT managed OR status IN ('pending','provisioning','failed','terminated') OR (provider_ref IS NOT NULL AND confirmed_at IS NOT NULL))");
        DB::statement("CREATE UNIQUE INDEX servers_provider_ref_unique ON servers (provider_account_id, provider_ref) WHERE provider_ref IS NOT NULL AND status NOT IN ('terminated','failed')");
        DB::statement('UPDATE servers s SET organization_id = v.organization_id, location_id = v.location_id, provider_account_id = v.provider_account_id FROM services v WHERE v.id = s.service_id');
        DB::statement("UPDATE servers SET kind = CASE virtualization WHEN 'dedicated' THEN 'dedicated' WHEN 'vds' THEN 'vds' ELSE 'vps' END");
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION nelsis_servers_fill_org() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF NEW.organization_id IS NULL THEN
                    SELECT organization_id INTO NEW.organization_id FROM services WHERE id = NEW.service_id;
                END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER servers_fill_org BEFORE INSERT ON servers FOR EACH ROW EXECUTE FUNCTION nelsis_servers_fill_org();
        SQL);
        DB::statement('ALTER TABLE servers ALTER COLUMN organization_id SET NOT NULL');

        // ---- operations ----------------------------------------------------------------------------
        Schema::create('compute_operations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('server_id')->nullable()->constrained('servers')->restrictOnDelete();
            $table->foreignUlid('provider_account_id')->constrained('provider_accounts')->restrictOnDelete();
            $table->string('action', 32);
            $table->string('status', 12)->default('queued');
            $table->string('stage', 12)->default('perform');
            $table->boolean('exclusive')->default(false);
            $table->smallInteger('attempts')->default(0);
            $table->smallInteger('max_attempts')->default(5);
            $table->smallInteger('polls')->default(0);
            $table->string('idempotency_key', 191)->unique();
            $table->jsonb('params')->nullable();
            $table->text('secrets')->nullable();
            $table->jsonb('result')->nullable();
            $table->string('provider_task', 191)->nullable();
            $table->text('error')->nullable();
            $table->string('error_kind', 12)->nullable();
            $table->timestampTz('next_attempt_at')->nullable();
            $table->timestampTz('deadline_at')->nullable();
            $table->nullableUlidMorphs('requested_by');
            $table->string('request_ip', 45)->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->timestampsTz();
            $table->index(['server_id', 'created_at']);
            $table->index(['status', 'next_attempt_at']);
        });
        DB::statement("ALTER TABLE compute_operations ADD CONSTRAINT compute_operations_status CHECK (status IN ('queued','running','waiting','retrying','succeeded','failed','dead','cancelled'))");
        DB::statement("CREATE UNIQUE INDEX compute_operations_one_exclusive ON compute_operations (server_id) WHERE exclusive AND status IN ('queued','running','waiting','retrying')");

        Schema::create('compute_operation_logs', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('compute_operation_id')->nullable()->constrained('compute_operations')->restrictOnDelete();
            $table->foreignUlid('provider_account_id')->constrained('provider_accounts')->restrictOnDelete();
            $table->smallInteger('attempt')->default(0);
            $table->string('method', 8);
            $table->string('url', 500);
            $table->smallInteger('status_code')->nullable();
            $table->integer('duration_ms')->nullable();
            $table->integer('rate_limit_remaining')->nullable();
            $table->text('request_excerpt')->nullable();
            $table->text('response_excerpt')->nullable();
            $table->text('error')->nullable();
            $table->timestampTz('created_at');
            $table->index(['compute_operation_id', 'created_at']);
        });
        DB::statement("SELECT nelsis_make_append_only('compute_operation_logs')");

        Schema::create('server_events', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('server_id')->constrained('servers')->restrictOnDelete();
            $table->string('type', 40);
            $table->string('from_status', 16)->nullable();
            $table->string('to_status', 16)->nullable();
            $table->foreignUlid('compute_operation_id')->nullable()->constrained('compute_operations')->restrictOnDelete();
            $table->nullableUlidMorphs('actor');
            $table->string('ip', 45)->nullable();
            $table->jsonb('detail')->nullable();
            $table->timestampTz('created_at');
            $table->index(['server_id', 'created_at']);
        });
        DB::statement("SELECT nelsis_make_append_only('server_events')");

        // ---- snapshots, keys, firewalls ------------------------------------------------------------
        Schema::create('compute_snapshots', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('server_id')->constrained('servers')->restrictOnDelete();
            $table->string('kind', 10);
            $table->string('name', 80);
            $table->string('provider_ref', 191)->nullable();
            $table->string('status', 10)->default('creating');
            $table->decimal('size_gb', 10, 2)->nullable();
            $table->nullableUlidMorphs('created_by');
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE compute_snapshots ADD CONSTRAINT compute_snapshots_kind CHECK (kind IN ('snapshot','backup'))");
        DB::statement("ALTER TABLE compute_snapshots ADD CONSTRAINT compute_snapshots_status CHECK (status IN ('creating','ready','failed','deleting','deleted'))");
        DB::statement("CREATE UNIQUE INDEX compute_snapshots_name ON compute_snapshots (server_id, name) WHERE status <> 'deleted'");

        Schema::create('compute_ssh_keys', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('fingerprint', 80);
            $table->string('algorithm', 40);
            $table->text('public_key');
            $table->unique(['organization_id', 'fingerprint']);
            $table->timestampsTz();
        });
        Schema::create('compute_ssh_key_refs', function (Blueprint $table) {
            $table->foreignUlid('ssh_key_id')->constrained('compute_ssh_keys')->cascadeOnDelete();
            $table->foreignUlid('provider_account_id')->constrained('provider_accounts')->cascadeOnDelete();
            $table->string('provider_ref', 191);
            $table->primary(['ssh_key_id', 'provider_account_id']);
        });
        Schema::create('server_ssh_keys', function (Blueprint $table) {
            $table->foreignUlid('server_id')->constrained('servers')->cascadeOnDelete();
            $table->foreignUlid('ssh_key_id')->constrained('compute_ssh_keys')->cascadeOnDelete();
            $table->primary(['server_id', 'ssh_key_id']);
        });
        Schema::create('compute_firewalls', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('name', 80);
            $table->jsonb('rules');
            $table->unique(['organization_id', 'name']);
            $table->timestampsTz();
        });
        Schema::table('servers', function (Blueprint $table) {
            $table->foreignUlid('firewall_id')->nullable()->constrained('compute_firewalls')->nullOnDelete();
        });

        // ---- monitoring ----------------------------------------------------------------------------
        Schema::create('compute_usage_samples', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('server_id')->constrained('servers')->cascadeOnDelete();
            $table->timestampTz('sampled_at');
            $table->smallInteger('interval_seconds')->default(300);
            $table->string('source', 10);
            $table->decimal('cpu_pct', 6, 2)->nullable();
            $table->bigInteger('mem_used_mb')->nullable();
            $table->bigInteger('mem_total_mb')->nullable();
            $table->decimal('disk_used_gb', 12, 2)->nullable();
            $table->bigInteger('disk_read_bytes')->nullable();
            $table->bigInteger('disk_write_bytes')->nullable();
            $table->bigInteger('net_in_bytes')->nullable();
            $table->bigInteger('net_out_bytes')->nullable();
            $table->unique(['server_id', 'source', 'sampled_at']);
            $table->index(['server_id', 'sampled_at']);
        });
        DB::statement("ALTER TABLE compute_usage_samples ADD CONSTRAINT compute_usage_samples_source CHECK (source IN ('provider','agent'))");

        // ---- GPU -----------------------------------------------------------------------------------
        Schema::create('gpu_devices', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('provider_account_id')->constrained('provider_accounts')->restrictOnDelete();
            $table->foreignUlid('gpu_model_id')->constrained('gpu_models')->restrictOnDelete();
            $table->string('node', 120)->default('');
            $table->string('device_ref', 191);
            $table->string('status', 12)->default('free');
            $table->foreignUlid('server_id')->nullable()->constrained('servers')->restrictOnDelete();
            $table->text('notes')->nullable();
            $table->unique(['provider_account_id', 'node', 'device_ref']);
            $table->index(['gpu_model_id', 'status']);
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE gpu_devices ADD CONSTRAINT gpu_devices_status CHECK (status IN ('free','allocated','maintenance','retired'))");
        DB::statement("ALTER TABLE gpu_devices ADD CONSTRAINT gpu_devices_owner CHECK ((status = 'allocated') = (server_id IS NOT NULL))");

        Schema::create('gpu_usage_samples', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('server_id')->constrained('servers')->cascadeOnDelete();
            $table->foreignUlid('gpu_model_id')->nullable()->constrained('gpu_models')->restrictOnDelete();
            $table->smallInteger('gpu_index')->default(0);
            $table->timestampTz('sampled_at');
            $table->smallInteger('interval_seconds')->default(60);
            $table->decimal('utilization_pct', 5, 2);
            $table->integer('vram_used_mb')->nullable();
            $table->integer('vram_total_mb')->nullable();
            $table->smallInteger('temperature_c')->nullable();
            $table->integer('power_w')->nullable();
            $table->unique(['server_id', 'gpu_index', 'sampled_at']);
            $table->index(['server_id', 'sampled_at']);
        });
        DB::statement('ALTER TABLE gpu_usage_samples ADD CONSTRAINT gpu_usage_samples_util CHECK (utilization_pct BETWEEN 0 AND 100)');

        Schema::create('compute_secrets', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('server_id')->constrained('servers')->cascadeOnDelete();
            $table->string('kind', 24);
            $table->text('value')->nullable();
            $table->timestampTz('expires_at');
            $table->timestampTz('revealed_at')->nullable();
            $table->timestampsTz();
            $table->index(['server_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('compute_secrets');
        Schema::dropIfExists('gpu_usage_samples');
        Schema::dropIfExists('gpu_devices');
        Schema::dropIfExists('compute_usage_samples');
        Schema::table('servers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('firewall_id');
        });
        Schema::dropIfExists('compute_firewalls');
        Schema::dropIfExists('server_ssh_keys');
        Schema::dropIfExists('compute_ssh_key_refs');
        Schema::dropIfExists('compute_ssh_keys');
        Schema::dropIfExists('compute_snapshots');
        DB::statement('DROP TABLE IF EXISTS server_events');
        DB::statement('DROP TABLE IF EXISTS compute_operation_logs');
        Schema::dropIfExists('compute_operations');
        DB::statement('DROP TRIGGER IF EXISTS servers_fill_org ON servers');
        DB::statement('DROP FUNCTION IF EXISTS nelsis_servers_fill_org()');
        DB::statement('DROP INDEX IF EXISTS servers_provider_ref_unique');
        foreach (['servers_kind', 'servers_status', 'servers_managed_confirmed'] as $c) {
            DB::statement("ALTER TABLE servers DROP CONSTRAINT IF EXISTS {$c}");
        }
        Schema::table('servers', function (Blueprint $table) {
            foreach (['organization_id', 'provider_account_id', 'location_id', 'compute_profile_id'] as $fk) {
                $table->dropConstrainedForeignId($fk);
            }
            $table->dropColumn(['kind', 'managed', 'status', 'previous_status', 'provider_ref', 'provider_node', 'status_message', 'confirmed_at', 'power_synced_at',
                'terminated_at', 'bandwidth_limit_gb', 'provider_info', 'agent_token_hash', 'agent_seen_at']);
        });
        Schema::dropIfExists('compute_profiles');
        DB::statement('ALTER TABLE os_templates DROP CONSTRAINT IF EXISTS os_templates_kind');
        Schema::table('os_templates', function (Blueprint $table) {
            $table->dropColumn(['kind', 'provider_ref', 'driver_version', 'cuda_version', 'gpu_vendor', 'min_disk_gb', 'sort']);
        });
        DB::statement('ALTER TABLE provider_accounts DROP CONSTRAINT IF EXISTS provider_accounts_rpm');
        Schema::table('provider_accounts', function (Blueprint $table) {
            $table->dropColumn(['verify_tls', 'settings', 'last_check_ok', 'requests_per_minute', 'rate_limited_until']);
        });
    }
};

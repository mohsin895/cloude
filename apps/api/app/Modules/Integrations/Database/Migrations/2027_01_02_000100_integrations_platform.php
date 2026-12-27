<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/* Phase 17: integration center (directory, connections, logs, health, alerts), the outbound webhook engine, and the
   developer platform (OAuth, API request log, token limits). Credentials and signing secrets are stored encrypted by the
   models; nothing in these tables holds a secret in clear text. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('integration_providers', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->string('slug', 60)->unique();
            $t->string('name', 120);
            $t->string('category', 30)->index();
            $t->text('description')->nullable();
            $t->string('website', 200)->nullable();
            $t->string('docs_url', 300)->nullable();
            $t->jsonb('auth');                       // {style, header, prefix, fields:[{key,label,secret}]}
            $t->string('base_url', 300)->nullable();
            $t->jsonb('versions');                   // [{version,status,note}]
            $t->string('default_version', 30)->nullable();
            $t->jsonb('health')->nullable();         // {method,path,expect}
            $t->jsonb('probes')->nullable();         // {capability: {method,path}}
            $t->jsonb('capabilities');               // declared by the directory, not proof
            $t->jsonb('webhook')->nullable();        // {header, algorithm, events}
            $t->jsonb('linked')->nullable();         // {module, path, tables} when a native module owns the credentials
            $t->boolean('enabled')->default(true);
            $t->boolean('is_custom')->default(false);
            $t->timestampsTz();
        });

        Schema::create('integration_connections', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('provider_id')->constrained('integration_providers')->cascadeOnDelete();
            $t->string('label', 120);
            $t->string('environment', 10)->default('sandbox');   // sandbox | production
            $t->string('api_version', 30)->nullable();
            $t->string('base_url', 300)->nullable();
            $t->text('credentials')->nullable();                 // encrypted array
            $t->boolean('enabled')->default(false);
            $t->string('status', 12)->default('untested');       // untested, healthy, degraded, down
            $t->jsonb('capabilities_detected')->nullable();
            $t->timestampTz('credentials_updated_at')->nullable();
            $t->timestampTz('last_tested_at')->nullable();
            $t->boolean('last_test_ok')->nullable();
            $t->string('last_test_message', 300)->nullable();
            $t->unsignedInteger('last_test_ms')->nullable();
            $t->unsignedSmallInteger('consecutive_failures')->default(0);
            $t->string('webhook_token', 48)->unique();           // path token of the inbound endpoint
            $t->text('webhook_secret')->nullable();              // encrypted; verifies inbound signatures
            $t->foreignUlid('created_by')->nullable()->constrained('staff_users')->nullOnDelete();
            $t->timestampsTz();
            $t->index(['enabled', 'environment']);
        });

        Schema::create('integration_logs', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('connection_id')->nullable()->constrained('integration_connections')->cascadeOnDelete();
            $t->foreignUlid('provider_id')->nullable()->constrained('integration_providers')->nullOnDelete();
            $t->string('direction', 10);                          // outbound, inbound, system
            $t->string('event', 60);
            $t->string('level', 8)->default('info');              // info, warning, error
            $t->unsignedSmallInteger('status_code')->nullable();
            $t->unsignedInteger('duration_ms')->nullable();
            $t->string('message', 500)->nullable();
            $t->jsonb('context')->nullable();                     // always passed through the redactor
            $t->timestampTz('created_at')->useCurrent()->index();
            $t->index(['connection_id', 'created_at']);
            $t->index(['level', 'created_at']);
        });

        Schema::create('integration_health_checks', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('connection_id')->constrained('integration_connections')->cascadeOnDelete();
            $t->boolean('ok');
            $t->unsignedSmallInteger('status_code')->nullable();
            $t->unsignedInteger('latency_ms')->nullable();
            $t->string('message', 300)->nullable();
            $t->timestampTz('checked_at')->useCurrent();
            $t->index(['connection_id', 'checked_at']);
        });

        Schema::create('integration_alerts', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('connection_id')->nullable()->constrained('integration_connections')->cascadeOnDelete();
            $t->foreignUlid('webhook_endpoint_id')->nullable();
            $t->string('kind', 30);                               // connection_down, connection_degraded, webhook_disabled, delivery_failures
            $t->string('severity', 10);                           // warning, critical
            $t->string('message', 400);
            $t->string('status', 12)->default('open');            // open, acknowledged, resolved
            $t->string('dedupe_key', 80);
            $t->timestampTz('opened_at')->useCurrent();
            $t->foreignUlid('acknowledged_by')->nullable()->constrained('staff_users')->nullOnDelete();
            $t->timestampTz('acknowledged_at')->nullable();
            $t->timestampTz('resolved_at')->nullable();
            $t->timestampTz('notified_at')->nullable();
            $t->timestampsTz();
        });
        DB::statement("CREATE UNIQUE INDEX integration_alerts_open_unique ON integration_alerts (dedupe_key) WHERE status <> 'resolved'");

        Schema::create('webhook_endpoints', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->nullable()->constrained('organizations')->cascadeOnDelete(); // null = platform endpoint managed by staff
            $t->string('url', 500);
            $t->string('description', 200)->nullable();
            $t->text('secret');                                   // encrypted signing secret
            $t->jsonb('events');                                  // ["invoice.paid", ...]
            $t->boolean('enabled')->default(true);
            $t->string('disabled_reason', 200)->nullable();
            $t->unsignedSmallInteger('consecutive_failures')->default(0);
            $t->timestampTz('last_success_at')->nullable();
            $t->timestampTz('last_failure_at')->nullable();
            $t->string('created_by_type', 20)->nullable();
            $t->string('created_by_id', 26)->nullable();
            $t->timestampsTz();
            $t->index(['organization_id', 'enabled']);
        });

        Schema::create('webhook_deliveries', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('endpoint_id')->constrained('webhook_endpoints')->cascadeOnDelete();
            $t->string('event_id', 40);
            $t->string('event_type', 60);
            $t->jsonb('payload');
            $t->string('status', 10)->default('pending');         // pending, retrying, delivered, failed, abandoned
            $t->unsignedSmallInteger('attempts')->default(0);
            $t->timestampTz('next_attempt_at')->nullable();
            $t->unsignedSmallInteger('last_status_code')->nullable();
            $t->string('last_error', 300)->nullable();
            $t->unsignedInteger('last_duration_ms')->nullable();
            $t->timestampTz('delivered_at')->nullable();
            $t->timestampsTz();
            $t->unique(['endpoint_id', 'event_id']);
            $t->index(['status', 'next_attempt_at']);
        });

        Schema::create('api_request_logs', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->unsignedBigInteger('token_id')->nullable()->index();
            $t->foreignUlid('organization_id')->nullable()->constrained('organizations')->cascadeOnDelete();
            $t->string('kind', 8);                                // api, oauth
            $t->string('environment', 8)->default('live');
            $t->string('method', 8);
            $t->string('route', 160);                             // route template, never the raw URL with ids or query
            $t->unsignedSmallInteger('status');
            $t->unsignedInteger('duration_ms');
            $t->string('ip', 45)->nullable();
            $t->string('user_agent', 160)->nullable();
            $t->string('error_code', 60)->nullable();
            $t->timestampTz('created_at')->useCurrent();
            $t->index(['organization_id', 'created_at']);
        });

        Schema::create('oauth_clients', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $t->string('name', 100);
            $t->string('description', 300)->nullable();
            $t->string('client_id', 40)->unique();
            $t->string('secret_hash', 64)->nullable();            // null = public client (PKCE only)
            $t->jsonb('redirect_uris');
            $t->jsonb('scopes');                                  // the most this client may ask for
            $t->foreignUlid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestampTz('revoked_at')->nullable();
            $t->timestampsTz();
        });

        Schema::create('oauth_authorization_codes', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->string('code_hash', 64)->unique();
            $t->foreignUlid('client_id')->constrained('oauth_clients')->cascadeOnDelete();
            $t->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $t->foreignUlid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $t->jsonb('scopes');
            $t->string('redirect_uri', 500);
            $t->string('code_challenge', 128);
            $t->timestampTz('expires_at');
            $t->timestampTz('used_at')->nullable();
            $t->timestampTz('created_at')->useCurrent();
        });

        Schema::create('oauth_refresh_tokens', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->string('token_hash', 64)->unique();
            $t->foreignUlid('client_id')->constrained('oauth_clients')->cascadeOnDelete();
            $t->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $t->foreignUlid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $t->jsonb('scopes');
            $t->unsignedBigInteger('access_token_id')->nullable();
            $t->timestampTz('expires_at');
            $t->timestampTz('used_at')->nullable();
            $t->timestampTz('revoked_at')->nullable();
            $t->timestampTz('created_at')->useCurrent();
        });

        Schema::table('personal_access_tokens', function (Blueprint $t) {
            $t->string('environment', 8)->default('live');
            $t->unsignedSmallInteger('rate_limit_per_minute')->nullable();
            $t->jsonb('ip_allowlist')->nullable();
            $t->string('oauth_client_id', 26)->nullable()->index();
        });
        DB::statement('ALTER TABLE personal_access_tokens DROP CONSTRAINT personal_access_tokens_kind_check');
        DB::statement("ALTER TABLE personal_access_tokens ADD CONSTRAINT personal_access_tokens_kind_check CHECK (kind IN ('session', 'api', 'oauth'))");
        DB::statement("ALTER TABLE personal_access_tokens ADD CONSTRAINT personal_access_tokens_environment_check CHECK (environment IN ('live', 'sandbox'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE personal_access_tokens DROP CONSTRAINT IF EXISTS personal_access_tokens_environment_check');
        DB::table('personal_access_tokens')->where('kind', 'oauth')->delete();
        DB::statement('ALTER TABLE personal_access_tokens DROP CONSTRAINT personal_access_tokens_kind_check');
        DB::statement("ALTER TABLE personal_access_tokens ADD CONSTRAINT personal_access_tokens_kind_check CHECK (kind IN ('session', 'api'))");
        Schema::table('personal_access_tokens', fn (Blueprint $t) => $t->dropColumn(['environment', 'rate_limit_per_minute', 'ip_allowlist', 'oauth_client_id']));
        foreach (['oauth_refresh_tokens', 'oauth_authorization_codes', 'oauth_clients', 'api_request_logs', 'webhook_deliveries', 'webhook_endpoints', 'integration_alerts', 'integration_health_checks', 'integration_logs', 'integration_connections', 'integration_providers'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};

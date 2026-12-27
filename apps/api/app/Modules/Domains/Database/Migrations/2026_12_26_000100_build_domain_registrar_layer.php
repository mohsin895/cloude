<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 11: registrar-independent domain system.
 *
 * A TLD is served by one registrar account (provider_accounts, provider type "registrar") or by staff
 * ("manual"). Every registrar-side change is a row in domain_operations that is retried, reconciled
 * against the registrar's own read-back and logged (redacted) in domain_operation_logs. Webhooks are
 * stored in domain_webhook_events and are only ever a hint to re-read the domain from the registrar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tlds', function (Blueprint $table) {
            $table->foreignUlid('registrar_account_id')->nullable()->constrained('provider_accounts')->nullOnDelete();
            $table->boolean('dnssec_supported')->default(false);
            $table->boolean('lock_supported')->default(true);
            $table->boolean('requires_extended_attributes')->default(false);
            $table->jsonb('registry_rules')->nullable(); // e.g. {"transfer_min_age_days":60,"notes":"..."}
        });

        Schema::table('domains', function (Blueprint $table) {
            $table->foreignUlid('registrar_account_id')->nullable()->constrained('provider_accounts')->nullOnDelete();
            $table->boolean('dnssec')->default(false);
            $table->string('registrar_state', 32)->nullable();
            $table->string('transfer_ref', 64)->nullable();
            $table->string('transfer_state', 32)->nullable();
            $table->text('transfer_message')->nullable();
            $table->timestampTz('transfer_started_at')->nullable();
            $table->timestampTz('registrar_synced_at')->nullable();
            $table->text('sync_error')->nullable();
            $table->timestampTz('last_renewed_at')->nullable();
            $table->timestampTz('transfer_out_authorized_at')->nullable();
        });

        Schema::table('domain_contacts', function (Blueprint $table) {
            $table->string('registrar_contact_ref', 64)->nullable();
        });

        Schema::create('domain_batches', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('action', 40);
            $table->jsonb('params')->nullable();
            $table->unsignedInteger('total');
            $table->string('created_by_type', 32)->nullable();
            $table->string('created_by_id', 26)->nullable();
            $table->timestampsTz();
        });

        Schema::create('domain_operations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('domain_id')->nullable()->constrained('domains')->nullOnDelete();
            $table->foreignUlid('organization_id')->nullable()->constrained('organizations')->nullOnDelete();
            $table->foreignUlid('registrar_account_id')->nullable()->constrained('provider_accounts')->nullOnDelete();
            $table->foreignUlid('batch_id')->nullable()->constrained('domain_batches')->nullOnDelete();
            $table->string('fqdn', 253);
            $table->string('action', 40);
            $table->jsonb('params')->nullable();
            $table->enum('status', ['queued', 'running', 'waiting', 'succeeded', 'failed', 'needs_review', 'cancelled'])->default('queued');
            $table->string('phase', 24)->nullable(); // "submit" | "confirm" | "reconcile"
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedSmallInteger('polls')->default(0);
            $table->string('idempotency_key', 160)->unique();
            $table->string('registrar_ref', 64)->nullable();
            $table->jsonb('result')->nullable();
            $table->text('error')->nullable();
            $table->string('error_kind', 16)->nullable();
            $table->timestampTz('next_attempt_at')->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->string('requested_by_type', 32)->nullable();
            $table->string('requested_by_id', 26)->nullable();
            $table->timestampsTz();
            $table->index(['status', 'next_attempt_at']);
            $table->index(['domain_id', 'created_at']);
        });

        Schema::create('domain_operation_logs', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('domain_operation_id')->nullable()->constrained('domain_operations')->nullOnDelete();
            $table->foreignUlid('provider_account_id')->nullable()->constrained('provider_accounts')->nullOnDelete();
            $table->unsignedSmallInteger('attempt')->default(0);
            $table->string('method', 8);
            $table->string('url', 500);
            $table->unsignedSmallInteger('status_code')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->text('request_excerpt')->nullable();
            $table->text('response_excerpt')->nullable();
            $table->text('error')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['domain_operation_id', 'created_at']);
        });
        DB::statement("SELECT nelsis_make_append_only('domain_operation_logs')");

        Schema::create('domain_webhook_events', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('provider_account_id')->constrained('provider_accounts')->cascadeOnDelete();
            $table->string('dedupe_key', 160);
            $table->string('event', 80)->nullable();
            $table->string('fqdn', 253)->nullable();
            $table->jsonb('payload');
            $table->enum('status', ['received', 'processed', 'ignored', 'failed'])->default('received');
            $table->text('note')->nullable();
            $table->timestampTz('processed_at')->nullable();
            $table->timestampsTz();
            $table->unique(['provider_account_id', 'dedupe_key']);
        });

        Schema::create('domain_reminders', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('domain_id')->constrained('domains')->cascadeOnDelete();
            $table->timestampTz('expires_at');
            $table->unsignedSmallInteger('days_before');
            $table->timestampTz('sent_at')->nullable();
            $table->timestampsTz();
            $table->unique(['domain_id', 'expires_at', 'days_before']);
        });

        // Renewals go through the normal cart, checkout and payment flow.
        foreach (['cart_items', 'order_items'] as $t) {
            DB::statement("ALTER TABLE {$t} DROP CONSTRAINT IF EXISTS {$t}_kind_check");
            DB::statement("ALTER TABLE {$t} ADD CONSTRAINT {$t}_kind_check CHECK (kind IN ('service','domain_register','domain_transfer','domain_renew'))");
        }
    }

    public function down(): void
    {
        foreach (['cart_items', 'order_items'] as $t) {
            DB::statement("ALTER TABLE {$t} DROP CONSTRAINT IF EXISTS {$t}_kind_check");
            DB::statement("ALTER TABLE {$t} ADD CONSTRAINT {$t}_kind_check CHECK (kind IN ('service','domain_register','domain_transfer'))");
        }
        Schema::dropIfExists('domain_reminders');
        Schema::dropIfExists('domain_webhook_events');
        Schema::dropIfExists('domain_operation_logs');
        Schema::dropIfExists('domain_operations');
        Schema::dropIfExists('domain_batches');
        Schema::table('domain_contacts', fn (Blueprint $t) => $t->dropColumn('registrar_contact_ref'));
        Schema::table('domains', function (Blueprint $t) {
            $t->dropConstrainedForeignId('registrar_account_id');
            $t->dropColumn(['dnssec', 'registrar_state', 'transfer_ref', 'transfer_state', 'transfer_message', 'transfer_started_at', 'registrar_synced_at', 'sync_error', 'last_renewed_at', 'transfer_out_authorized_at']);
        });
        Schema::table('tlds', function (Blueprint $t) {
            $t->dropConstrainedForeignId('registrar_account_id');
            $t->dropColumn(['dnssec_supported', 'lock_supported', 'requires_extended_attributes', 'registry_rules']);
        });
    }
};

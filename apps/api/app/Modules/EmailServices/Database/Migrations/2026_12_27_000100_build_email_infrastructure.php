<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 12: business email and email infrastructure.
 *
 * Two separate families that share nothing but the generic provider/provider_accounts tables:
 *  - mailbox hosting (provider type "mailbox_hosting"): customer domains, mailboxes, quota, spam settings, migration. Every
 *    change at the platform is a row in mail_operations (idempotent, retried, reconciled by read-back, redacted logs).
 *  - transactional delivery (provider type "transactional_email"): the platform's own outbound mail (invoices, password resets,
 *    alerts). Never used for customer mailboxes. Messages and provider events are recorded in transactional_* tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE providers DROP CONSTRAINT IF EXISTS providers_type_check');
        DB::statement("ALTER TABLE providers ADD CONSTRAINT providers_type_check CHECK (type IN ('manual','hosting_panel','virtualization','cloud','dedicated','registrar','email','mailbox_hosting','transactional_email','ssl','cdn','backup'))");

        Schema::create('email_packages', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('plan_id')->nullable()->unique()->constrained('plans')->nullOnDelete();
            $table->string('name', 120);
            $table->unsignedInteger('mailboxes_included');
            $table->unsignedInteger('domains_included')->default(1);
            $table->unsignedInteger('storage_per_mailbox_mb');   // default quota for a new mailbox
            $table->unsignedInteger('max_mailbox_quota_mb');     // a single mailbox may not be set above this
            $table->unsignedInteger('storage_pool_mb');          // total of all mailbox quotas of the service
            $table->unsignedInteger('send_limit_per_hour')->default(200);
            $table->jsonb('features')->default('{}');            // {"spam_filtering":true,"anti_phishing":true,"migration":true}
            $table->boolean('active')->default(true);
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE email_packages ADD CONSTRAINT email_packages_sizes_check CHECK (mailboxes_included > 0 AND storage_per_mailbox_mb > 0 AND max_mailbox_quota_mb >= storage_per_mailbox_mb AND storage_pool_mb >= storage_per_mailbox_mb)');

        Schema::table('services', function (Blueprint $table) {
            // the mailbox platform a business email service lives on, and the package it was sold as
            $table->foreignUlid('mail_account_id')->nullable()->constrained('provider_accounts')->nullOnDelete();
        });

        Schema::table('mail_domains', function (Blueprint $table) {
            $table->foreignUlid('provider_account_id')->nullable()->constrained('provider_accounts')->nullOnDelete();
            $table->string('status', 24)->default('pending_verification');
            $table->string('verification_token', 64)->nullable();
            $table->string('ownership_status', 16)->default('pending');   // pending | verified | failed
            $table->string('mx_status', 16)->default('unknown');          // unknown | ok | missing | invalid | external
            $table->string('mx_mode', 16)->default('hosted');             // hosted: our platform receives mail; external: the customer keeps their own MX
            $table->string('dmarc_policy', 16)->default('none');          // the policy our recommended record uses
            $table->string('dmarc_report_address', 255)->nullable();
            $table->jsonb('previous_mx')->nullable();                     // MX set before cut-over, for rollback
            $table->jsonb('dns_observed')->nullable();                    // what the last real DNS lookup returned
            $table->timestampTz('dns_checked_at')->nullable();
            $table->string('provider_ref', 128)->nullable();
            $table->string('provider_state', 16)->default('none');        // none | pending | active | error
            $table->text('provider_error')->nullable();
            $table->string('spam_level', 12)->default('balanced');        // relaxed | balanced | strict
            $table->boolean('phishing_protection')->default(true);
            $table->jsonb('allow_senders')->default('[]');
            $table->jsonb('block_senders')->default('[]');
            $table->timestampTz('provider_synced_at')->nullable();
            $table->unsignedInteger('queue_size')->nullable();
            $table->unsignedInteger('quarantine_count')->nullable();
        });
        DB::statement("ALTER TABLE mail_domains ADD CONSTRAINT mail_domains_status_check CHECK (status IN ('pending_verification','verified','active','suspended','deleting','error'))");
        DB::statement("ALTER TABLE mail_domains ADD CONSTRAINT mail_domains_mx_mode_check CHECK (mx_mode IN ('hosted','external'))");
        DB::statement("ALTER TABLE mail_domains ADD CONSTRAINT mail_domains_dmarc_policy_check CHECK (dmarc_policy IN ('none','quarantine','reject'))");
        DB::statement("ALTER TABLE mail_domains ADD CONSTRAINT mail_domains_spam_level_check CHECK (spam_level IN ('relaxed','balanced','strict'))");
        // Existing demo rows predate verification: they stay as they were (not claimed verified).
        DB::statement("UPDATE mail_domains SET ownership_status = CASE WHEN verified_at IS NOT NULL THEN 'verified' ELSE 'pending' END, status = CASE WHEN verified_at IS NOT NULL THEN 'verified' ELSE 'pending_verification' END");

        DB::statement('ALTER TABLE mailboxes DROP CONSTRAINT IF EXISTS mailboxes_status_check');
        Schema::table('mailboxes', function (Blueprint $table) {
            $table->string('display_name', 120)->nullable();
            $table->string('provider_ref', 128)->nullable();
            $table->unsignedBigInteger('used_bytes')->nullable();
            $table->unsignedInteger('message_count')->nullable();
            $table->timestampTz('usage_synced_at')->nullable();
            $table->unsignedSmallInteger('quota_alert_pct')->default(0);   // highest threshold already notified (0, 80, 90, 100)
            $table->timestampTz('password_changed_at')->nullable();
            $table->boolean('force_password_change')->default(false);
            $table->text('error')->nullable();
            $table->timestampTz('suspended_at')->nullable();
        });
        DB::statement("ALTER TABLE mailboxes ADD CONSTRAINT mailboxes_status_check CHECK (status IN ('provisioning','active','suspended','deleting','error'))");

        Schema::create('mail_operations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('mail_domain_id')->nullable()->constrained('mail_domains')->nullOnDelete();
            $table->foreignUlid('mailbox_id')->nullable()->constrained('mailboxes')->nullOnDelete();
            $table->foreignUlid('organization_id')->nullable()->constrained('organizations')->nullOnDelete();
            $table->foreignUlid('provider_account_id')->nullable()->constrained('provider_accounts')->nullOnDelete();
            $table->string('subject', 320);                     // domain or address, for staff
            $table->string('action', 40);
            $table->jsonb('params')->nullable();
            $table->enum('status', ['queued', 'running', 'waiting', 'succeeded', 'failed', 'needs_review', 'cancelled'])->default('queued');
            $table->string('phase', 24)->nullable();            // submit | confirm | reconcile
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedSmallInteger('polls')->default(0);
            $table->string('idempotency_key', 160)->unique();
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
            $table->index(['mail_domain_id', 'created_at']);
            $table->index(['mailbox_id', 'created_at']);
        });

        Schema::create('mail_operation_logs', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('mail_operation_id')->nullable()->constrained('mail_operations')->nullOnDelete();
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
            $table->index(['mail_operation_id', 'created_at']);
        });
        DB::statement("SELECT nelsis_make_append_only('mail_operation_logs')");

        Schema::create('mail_migrations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('mailbox_id')->constrained('mailboxes')->cascadeOnDelete();
            $table->foreignUlid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('source_host', 253);
            $table->unsignedSmallInteger('source_port')->default(993);
            $table->string('source_user', 255);                    // the source password is never stored
            $table->string('encryption', 8)->default('ssl');      // ssl | tls (starttls); plain text is refused
            $table->unsignedSmallInteger('interval_minutes')->default(20);
            $table->boolean('delete_from_source')->default(false);
            $table->string('provider_ref', 64)->nullable();
            $table->string('status', 16)->default('queued');      // queued | running | idle | failed | stopped | removed
            $table->timestampTz('last_run_at')->nullable();
            $table->text('last_message')->nullable();
            $table->string('created_by_type', 32)->nullable();
            $table->string('created_by_id', 26)->nullable();
            $table->timestampsTz();
            $table->index(['mailbox_id', 'status']);
        });
        DB::statement("ALTER TABLE mail_migrations ADD CONSTRAINT mail_migrations_enc_check CHECK (encryption IN ('ssl','tls'))");

        Schema::create('mail_queue_samples', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('provider_account_id')->constrained('provider_accounts')->cascadeOnDelete();
            $table->unsignedInteger('queue_size');
            $table->unsignedInteger('deferred')->default(0);
            $table->unsignedInteger('quarantined')->default(0);
            $table->timestampTz('captured_at')->useCurrent();
            $table->index(['provider_account_id', 'captured_at']);
        });

        // ---- Transactional delivery (platform outbound mail). Nothing here touches customer mailboxes. ----
        Schema::create('transactional_domains', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('provider_account_id')->constrained('provider_accounts')->cascadeOnDelete();
            $table->string('domain', 253);
            $table->string('provider_ref', 64)->nullable();
            $table->string('dkim_host', 255)->nullable();
            $table->text('dkim_value')->nullable();
            $table->string('return_path_host', 255)->nullable();
            $table->string('return_path_value', 255)->nullable();
            $table->boolean('dkim_verified')->default(false);
            $table->boolean('return_path_verified')->default(false);
            $table->timestampTz('checked_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestampsTz();
            $table->unique(['provider_account_id', 'domain']);
        });

        Schema::create('transactional_messages', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('provider_account_id')->nullable()->constrained('provider_accounts')->nullOnDelete();
            $table->foreignUlid('organization_id')->nullable()->constrained('organizations')->nullOnDelete();
            $table->string('category', 40)->default('system');     // invoice | security | notification | system | test
            $table->string('to_address', 320);
            $table->string('from_address', 320)->nullable();
            $table->string('subject', 255)->nullable();
            $table->string('provider_message_id', 128)->nullable();
            $table->string('status', 16)->default('queued');       // queued | accepted | delivered | bounced | complaint | failed | suppressed
            $table->text('detail')->nullable();
            $table->timestampTz('accepted_at')->nullable();
            $table->timestampTz('delivered_at')->nullable();
            $table->timestampsTz();
            $table->index(['provider_account_id', 'provider_message_id']);
            $table->index(['status', 'created_at']);
            $table->index(['to_address']);
        });

        Schema::create('transactional_events', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('provider_account_id')->constrained('provider_accounts')->cascadeOnDelete();
            $table->string('dedupe_key', 160);
            $table->string('event', 24);                            // delivered | bounced | complaint | deferred | opened | other
            $table->string('recipient', 320)->nullable();
            $table->string('provider_message_id', 128)->nullable();
            $table->text('detail')->nullable();
            $table->boolean('hard')->default(false);
            $table->jsonb('payload');
            $table->enum('status', ['received', 'processed', 'ignored', 'failed'])->default('received');
            $table->timestampTz('occurred_at')->nullable();
            $table->timestampsTz();
            $table->unique(['provider_account_id', 'dedupe_key']);
            $table->index(['event', 'created_at']);
        });

        Schema::create('mail_suppressions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('address', 320)->unique();
            $table->string('reason', 16);                           // bounce | complaint | manual
            $table->foreignUlid('provider_account_id')->nullable()->constrained('provider_accounts')->nullOnDelete();
            $table->text('detail')->nullable();
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE mail_suppressions ALTER COLUMN address TYPE citext');
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_suppressions');
        Schema::dropIfExists('transactional_events');
        Schema::dropIfExists('transactional_messages');
        Schema::dropIfExists('transactional_domains');
        Schema::dropIfExists('mail_queue_samples');
        Schema::dropIfExists('mail_migrations');
        Schema::dropIfExists('mail_operation_logs');
        Schema::dropIfExists('mail_operations');
        DB::statement('ALTER TABLE mailboxes DROP CONSTRAINT IF EXISTS mailboxes_status_check');
        Schema::table('mailboxes', fn (Blueprint $t) => $t->dropColumn(['display_name', 'provider_ref', 'used_bytes', 'message_count', 'usage_synced_at', 'quota_alert_pct', 'password_changed_at', 'force_password_change', 'error', 'suspended_at']));
        DB::statement("UPDATE mailboxes SET status = 'active' WHERE status NOT IN ('active','suspended')");
        DB::statement("ALTER TABLE mailboxes ADD CONSTRAINT mailboxes_status_check CHECK (status IN ('active','suspended'))");
        foreach (['mail_domains_status_check', 'mail_domains_mx_mode_check', 'mail_domains_dmarc_policy_check', 'mail_domains_spam_level_check'] as $c) {
            DB::statement("ALTER TABLE mail_domains DROP CONSTRAINT IF EXISTS {$c}");
        }
        Schema::table('mail_domains', function (Blueprint $t) {
            $t->dropConstrainedForeignId('provider_account_id');
            $t->dropColumn(['status', 'verification_token', 'ownership_status', 'mx_status', 'mx_mode', 'dmarc_policy', 'dmarc_report_address', 'previous_mx', 'dns_observed', 'dns_checked_at', 'provider_ref', 'provider_state',
                'provider_error', 'spam_level', 'phishing_protection', 'allow_senders', 'block_senders', 'provider_synced_at', 'queue_size', 'quarantine_count']);
        });
        Schema::table('services', fn (Blueprint $t) => $t->dropConstrainedForeignId('mail_account_id'));
        Schema::dropIfExists('email_packages');
        DB::statement('ALTER TABLE providers DROP CONSTRAINT IF EXISTS providers_type_check');
        DB::statement("ALTER TABLE providers ADD CONSTRAINT providers_type_check CHECK (type IN ('manual','hosting_panel','virtualization','cloud','dedicated','registrar','email','ssl','cdn','backup'))");
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Phase 14, support centre: categories, ticket history, SLA breach and escalation state, satisfaction
 * surveys, attachment security columns, live chat, staff presence and anti-spam rules.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_categories', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('department_id')->nullable()->constrained('support_departments')->nullOnDelete();
            $table->string('slug', 60)->unique();
            $table->string('name', 120);
            $table->boolean('active')->default(true);
            $table->integer('sort')->default(0);
            $table->timestampsTz();
        });

        // Which staff handle which department (ticket assignment and chat routing).
        Schema::create('support_department_staff', function (Blueprint $table) {
            $table->foreignUlid('department_id')->constrained('support_departments')->cascadeOnDelete();
            $table->foreignUlid('staff_user_id')->constrained('staff_users')->cascadeOnDelete();
            $table->boolean('lead')->default(false); // leads receive escalations
            $table->primary(['department_id', 'staff_user_id']);
        });

        Schema::table('tickets', function (Blueprint $table) {
            $table->foreignUlid('category_id')->nullable()->constrained('support_categories')->nullOnDelete();
            $table->string('requester_name', 120)->nullable();
            $table->string('requester_email', 320)->nullable();
            $table->smallInteger('escalation_level')->default(0);
            $table->timestampTz('escalated_at')->nullable();
            $table->timestampTz('first_response_breached_at')->nullable();
            $table->timestampTz('resolution_breached_at')->nullable();
            $table->timestampTz('sla_paused_at')->nullable();
            $table->smallInteger('spam_score')->default(0);
            $table->boolean('is_spam')->default(false);
            $table->timestampTz('last_customer_message_at')->nullable();
            $table->timestampTz('last_staff_message_at')->nullable();
            $table->index(['is_spam', 'status']);
            $table->index(['assigned_to']);
        });
        DB::statement('ALTER TABLE tickets ALTER COLUMN "requester_email" TYPE citext');
        DB::statement('ALTER TABLE tickets ADD CONSTRAINT tickets_escalation_check CHECK (escalation_level BETWEEN 0 AND 3)');
        DB::statement('ALTER TABLE tickets ADD CONSTRAINT tickets_requester_check CHECK (opened_by IS NOT NULL OR requester_email IS NOT NULL) NOT VALID');

        Schema::create('ticket_events', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('ticket_id')->constrained('tickets')->cascadeOnDelete();
            $table->string('actor_type', 32)->nullable(); // users, staff_users or null for the system
            $table->string('actor_id', 26)->nullable();
            $table->string('event', 40);
            $table->jsonb('data')->nullable();
            $table->boolean('customer_visible')->default(false);
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['ticket_id', 'created_at']);
        });

        Schema::create('ticket_surveys', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('ticket_id')->unique()->constrained('tickets')->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->timestampTz('requested_at');
            $table->timestampTz('expires_at');
            $table->timestampTz('submitted_at')->nullable();
            $table->smallInteger('rating')->nullable();
            $table->string('comment', 2000)->nullable();
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE ticket_surveys ADD CONSTRAINT ticket_surveys_rating_check CHECK (rating IS NULL OR rating BETWEEN 1 AND 5)');

        // Live chat -------------------------------------------------------------------------------------
        Schema::create('chat_conversations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('organization_id')->nullable()->constrained('organizations')->nullOnDelete();
            $table->string('visitor_name', 120);
            $table->string('visitor_email', 320)->nullable();
            $table->boolean('identity_verified')->default(false); // true only for signed-in customers
            $table->char('visitor_token_hash', 64)->unique();
            $table->foreignUlid('department_id')->constrained('support_departments')->restrictOnDelete();
            $table->string('topic', 200)->nullable();
            $table->enum('status', ['waiting', 'active', 'ended'])->default('waiting');
            $table->foreignUlid('assigned_to')->nullable()->constrained('staff_users')->nullOnDelete();
            $table->foreignUlid('ticket_id')->nullable()->constrained('tickets')->nullOnDelete();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestampTz('assigned_at')->nullable();
            $table->timestampTz('first_agent_reply_at')->nullable();
            $table->timestampTz('last_message_at')->nullable();
            $table->timestampTz('customer_seen_at')->nullable();
            $table->timestampTz('agent_seen_at')->nullable();
            $table->timestampTz('ended_at')->nullable();
            $table->enum('ended_by', ['customer', 'agent', 'system'])->nullable();
            $table->string('end_reason', 40)->nullable();
            $table->smallInteger('rating')->nullable();
            $table->index(['status', 'department_id']);
            $table->index(['assigned_to', 'status']);
            $table->index(['user_id']);
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE chat_conversations ADD CONSTRAINT chat_rating_check CHECK (rating IS NULL OR rating BETWEEN 1 AND 5)');
        DB::statement('ALTER TABLE chat_conversations ALTER COLUMN "visitor_email" TYPE citext');

        Schema::create('chat_messages', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('conversation_id')->constrained('chat_conversations')->cascadeOnDelete();
            $table->enum('sender', ['customer', 'agent', 'system']);
            $table->foreignUlid('staff_user_id')->nullable()->constrained('staff_users')->nullOnDelete();
            $table->text('body');
            $table->timestampTz('created_at')->useCurrent();
        });
        DB::statement('ALTER TABLE chat_messages ADD COLUMN seq bigint GENERATED ALWAYS AS IDENTITY');
        DB::statement('CREATE UNIQUE INDEX chat_messages_seq_unique ON chat_messages (seq)');
        DB::statement('CREATE INDEX chat_messages_conversation_seq ON chat_messages (conversation_id, seq)');

        Schema::create('chat_transfers', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('conversation_id')->constrained('chat_conversations')->cascadeOnDelete();
            $table->foreignUlid('from_staff_id')->nullable()->constrained('staff_users')->nullOnDelete();
            $table->foreignUlid('to_staff_id')->nullable()->constrained('staff_users')->nullOnDelete();
            $table->foreignUlid('to_department_id')->nullable()->constrained('support_departments')->nullOnDelete();
            $table->string('reason', 300)->nullable();
            $table->timestampTz('created_at')->useCurrent();
        });

        Schema::create('staff_presence', function (Blueprint $table) {
            $table->foreignUlid('staff_user_id')->primary()->constrained('staff_users')->cascadeOnDelete();
            $table->enum('status', ['online', 'away', 'offline'])->default('offline');
            $table->smallInteger('max_chats')->default(3);
            $table->timestampTz('last_seen_at')->nullable();
        });

        // Attachments: shared by tickets and chat; the scan verdict gates every download. ----------------
        DB::statement('ALTER TABLE ticket_attachments ALTER COLUMN ticket_message_id DROP NOT NULL');
        Schema::table('ticket_attachments', function (Blueprint $table) {
            $table->foreignUlid('chat_message_id')->nullable()->constrained('chat_messages')->cascadeOnDelete();
            $table->char('sha256', 64)->nullable();
            $table->string('detected_mime', 127)->nullable();
            $table->string('uploader_type', 32)->nullable();
            $table->string('uploader_id', 26)->nullable();
            $table->string('scanner', 40)->nullable();
            $table->string('scan_note', 300)->nullable();
            $table->index(['sha256']);
        });
        DB::statement('ALTER TABLE ticket_attachments DROP CONSTRAINT IF EXISTS ticket_attachments_scan_result_check');
        DB::statement("ALTER TABLE ticket_attachments ADD CONSTRAINT ticket_attachments_scan_result_check CHECK (scan_result IN ('pending','clean','infected','quarantined'))");
        DB::statement('ALTER TABLE ticket_attachments ADD CONSTRAINT ticket_attachments_owner_check CHECK (ticket_message_id IS NOT NULL OR chat_message_id IS NOT NULL)');

        // Anti-spam rules edited by staff: weighted terms and blocked senders.
        Schema::create('support_spam_rules', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->enum('kind', ['term', 'email', 'domain']);
            $table->string('pattern', 200);
            $table->smallInteger('weight')->default(3);
            $table->boolean('active')->default(true);
            $table->unique(['kind', 'pattern']);
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('support_spam_rules');

        // Attachments go back to ticket-only. Chat attachments cannot exist without chat messages, so they are removed first.
        DB::statement('ALTER TABLE ticket_attachments DROP CONSTRAINT IF EXISTS ticket_attachments_owner_check');
        DB::table('ticket_attachments')->whereNull('ticket_message_id')->delete();
        DB::table('ticket_attachments')->where('scan_result', 'quarantined')->update(['scan_result' => 'infected']);
        DB::statement('ALTER TABLE ticket_attachments DROP CONSTRAINT IF EXISTS ticket_attachments_scan_result_check');
        DB::statement("ALTER TABLE ticket_attachments ADD CONSTRAINT ticket_attachments_scan_result_check CHECK (scan_result IN ('pending','clean','infected'))");
        Schema::table('ticket_attachments', function (Blueprint $table) {
            $table->dropIndex(['sha256']);
            $table->dropConstrainedForeignId('chat_message_id');
            $table->dropColumn(['sha256', 'detected_mime', 'uploader_type', 'uploader_id', 'scanner', 'scan_note']);
        });
        DB::statement('ALTER TABLE ticket_attachments ALTER COLUMN ticket_message_id SET NOT NULL');

        Schema::dropIfExists('staff_presence');
        Schema::dropIfExists('chat_transfers');
        Schema::dropIfExists('chat_messages');
        Schema::dropIfExists('chat_conversations');
        Schema::dropIfExists('ticket_surveys');
        Schema::dropIfExists('ticket_events');

        DB::statement('ALTER TABLE tickets DROP CONSTRAINT IF EXISTS tickets_requester_check');
        DB::statement('ALTER TABLE tickets DROP CONSTRAINT IF EXISTS tickets_escalation_check');
        Schema::table('tickets', function (Blueprint $table) {
            $table->dropIndex(['is_spam', 'status']);
            $table->dropIndex(['assigned_to']);
            $table->dropConstrainedForeignId('category_id');
            $table->dropColumn(['requester_name', 'requester_email', 'escalation_level', 'escalated_at', 'first_response_breached_at', 'resolution_breached_at', 'sla_paused_at', 'spam_score', 'is_spam', 'last_customer_message_at', 'last_staff_message_at']);
        });

        Schema::dropIfExists('support_department_staff');
        Schema::dropIfExists('support_categories');
    }
};

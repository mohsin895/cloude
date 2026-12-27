<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Phase 14, notification centre: per-person channel preferences, a delivery log with de-duplication,
 * push devices, WhatsApp consent, and approval state for provider templates.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_preferences', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('notifiable_type', 32);
            $table->string('notifiable_id', 26);
            $table->string('topic_group', 40);
            $table->string('channel', 16);
            $table->boolean('enabled');
            $table->timestampsTz();
            $table->unique(['notifiable_type', 'notifiable_id', 'topic_group', 'channel'], 'notification_preferences_unique');
        });

        Schema::create('notification_deliveries', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('notifiable_type', 32)->nullable();
            $table->string('notifiable_id', 26)->nullable();
            $table->foreignUlid('organization_id')->nullable()->constrained('organizations')->nullOnDelete();
            $table->string('topic', 80);
            $table->string('channel', 16);
            $table->enum('status', ['queued', 'sent', 'failed', 'skipped'])->default('queued');
            $table->string('reason', 200)->nullable();         // why it was skipped
            $table->string('dedupe_key', 190)->nullable();
            $table->string('provider', 32)->nullable();
            $table->string('provider_ref', 190)->nullable();
            $table->text('error')->nullable();
            $table->string('title', 200)->nullable();
            $table->smallInteger('attempts')->default(0);
            $table->timestampTz('sent_at')->nullable();
            $table->timestampsTz();
            $table->unique(['dedupe_key', 'channel'], 'notification_deliveries_dedupe');
            $table->index(['notifiable_type', 'notifiable_id', 'created_at']);
            $table->index(['status', 'channel']);
        });

        Schema::create('push_devices', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->text('token');                  // encrypted at rest (cast on the model)
            $table->string('platform', 16);         // web, android, ios
            $table->string('label', 120)->nullable();
            $table->timestampTz('last_seen_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampsTz();
        });

        Schema::create('whatsapp_opt_ins', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->string('phone', 20);
            $table->enum('status', ['pending', 'confirmed', 'revoked'])->default('pending');
            $table->char('code_hash', 64)->nullable();
            $table->timestampTz('code_expires_at')->nullable();
            $table->smallInteger('code_attempts')->default(0);
            $table->timestampTz('confirmed_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampsTz();
        });

        // Templates may now exist for push and WhatsApp too; WhatsApp needs a provider-approved template.
        DB::statement('ALTER TABLE notification_templates DROP CONSTRAINT IF EXISTS notification_templates_channel_check');
        DB::statement("ALTER TABLE notification_templates ADD CONSTRAINT notification_templates_channel_check CHECK (channel IN ('mail','sms','database','push','whatsapp'))");
        Schema::table('notification_templates', function (Blueprint $table) {
            $table->string('provider_template', 120)->nullable();
            $table->string('approval_status', 16)->default('none');
        });
        DB::statement("ALTER TABLE notification_templates ADD CONSTRAINT notification_templates_approval_check CHECK (approval_status IN ('none','pending','approved','rejected'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE notification_templates DROP CONSTRAINT IF EXISTS notification_templates_approval_check');
        Schema::table('notification_templates', function (Blueprint $table) {
            $table->dropColumn(['provider_template', 'approval_status']);
        });
        // Push and WhatsApp templates cannot exist under the earlier three-channel rule.
        DB::table('notification_templates')->whereIn('channel', ['push', 'whatsapp'])->delete();
        DB::statement('ALTER TABLE notification_templates DROP CONSTRAINT IF EXISTS notification_templates_channel_check');
        DB::statement("ALTER TABLE notification_templates ADD CONSTRAINT notification_templates_channel_check CHECK (channel IN ('mail','sms','database'))");

        Schema::dropIfExists('whatsapp_opt_ins');
        Schema::dropIfExists('push_devices');
        Schema::dropIfExists('notification_deliveries');
        Schema::dropIfExists('notification_preferences');
    }
};

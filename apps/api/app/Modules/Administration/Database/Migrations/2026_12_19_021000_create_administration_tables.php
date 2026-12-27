<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Administration module schema. Generated from tools/schema/spec.py for the initial release; from now on this
 * file is immutable once deployed. Change the schema with a new migration (docs/database/migrations.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        // Setting
        Schema::create('settings', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('group', 64);
            $table->string('key', 120);
            $table->jsonb('value')->nullable();
            $table->text('secret_value')->nullable();
            $table->boolean('is_secret')->default(false);
            $table->foreignUlid('updated_by')->nullable()->constrained('staff_users')->nullOnDelete();
            $table->unique(['group', 'key']);
            $table->timestampsTz();
        });

        // FeatureFlag
        Schema::create('feature_flags', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('key', 80)->unique();
            $table->boolean('enabled')->default(false);
            $table->jsonb('rules')->nullable();
            $table->string('description', 300)->nullable();
            $table->timestampsTz();
        });

        // Announcement
        Schema::create('announcements', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('title', 200);
            $table->text('body_md');
            $table->enum('level', ['info', 'maintenance', 'incident'])->default('info');
            $table->timestampTz('starts_at');
            $table->timestampTz('ends_at')->nullable();
            $table->boolean('published')->default(false);
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE announcements ADD CONSTRAINT announcements_check_1 CHECK (ends_at IS NULL OR ends_at > starts_at)');

        // NotificationTemplate
        Schema::create('notification_templates', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('key', 80);
            $table->enum('channel', ['mail', 'sms', 'database']);
            $table->string('locale', 10)->default('en');
            $table->string('subject', 200)->nullable();
            $table->text('body');
            $table->boolean('active')->default(true);
            $table->unique(['key', 'channel', 'locale']);
            $table->timestampsTz();
        });

        // DataExportRequest
        Schema::create('data_export_requests', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->constrained('users')->cascadeOnDelete();
            $table->enum('status', ['requested', 'processing', 'ready', 'expired', 'failed'])->default('requested');
            $table->string('path', 500)->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('data_export_requests');
        Schema::dropIfExists('notification_templates');
        Schema::dropIfExists('announcements');
        Schema::dropIfExists('feature_flags');
        Schema::dropIfExists('settings');
    }
};

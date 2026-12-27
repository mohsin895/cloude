<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Security module schema. Generated from tools/schema/spec.py for the initial release; from now on this
 * file is immutable once deployed. Change the schema with a new migration (docs/database/migrations.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        // LoginAttempt · append-only (UPDATE/DELETE blocked by trigger)
        Schema::create('login_attempts', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->enum('guard', ['customer', 'staff']);
            $table->string('email', 320);
            $table->ipAddress('ip');
            $table->string('user_agent', 500)->nullable();
            $table->boolean('succeeded');
            $table->string('failure_reason', 64)->nullable();
            $table->timestampTz('attempted_at');
            $table->index(['email', 'attempted_at']);
            $table->index(['ip', 'attempted_at']);
        });
        DB::statement('ALTER TABLE login_attempts ALTER COLUMN "email" TYPE citext');
        DB::statement('SELECT nelsis_make_append_only(\'login_attempts\')');

        // SecurityEvent · append-only (UPDATE/DELETE blocked by trigger)
        Schema::create('security_events', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->nullableUlidMorphs('actor');
            $table->string('type', 64);
            $table->enum('severity', ['info', 'warning', 'critical'])->default('info');
            $table->ipAddress('ip')->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->jsonb('context')->nullable();
            $table->index(['type', 'created_at']);
            $table->timestampsTz();
        });
        DB::statement('SELECT nelsis_make_append_only(\'security_events\')');

        // IpBlock
        Schema::create('ip_blocks', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('cidr', 43)->unique();
            $table->string('reason', 300);
            $table->timestampTz('expires_at')->nullable();
            $table->foreignUlid('created_by')->nullable()->constrained('staff_users')->nullOnDelete();
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE ip_blocks ALTER COLUMN "cidr" TYPE cidr USING "cidr"::cidr');

        // AbuseReport
        Schema::create('abuse_reports', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('service_id')->nullable()->constrained('services')->nullOnDelete();
            $table->string('reporter_email', 320);
            $table->enum('category', ['spam', 'phishing', 'malware', 'copyright', 'other']);
            $table->text('description');
            $table->jsonb('evidence')->nullable();
            $table->enum('status', ['received', 'investigating', 'actioned', 'dismissed'])->default('received');
            $table->foreignUlid('handled_by')->nullable()->constrained('staff_users')->nullOnDelete();
            $table->foreignUlid('ticket_id')->nullable()->constrained('tickets')->nullOnDelete();
            $table->timestampTz('resolved_at')->nullable();
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE abuse_reports ALTER COLUMN "reporter_email" TYPE citext');
    }

    public function down(): void
    {
        Schema::dropIfExists('abuse_reports');
        Schema::dropIfExists('ip_blocks');
        Schema::dropIfExists('security_events');
        Schema::dropIfExists('login_attempts');
    }
};

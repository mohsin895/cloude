<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Support module schema. Generated from tools/schema/spec.py for the initial release; from now on this
 * file is immutable once deployed. Change the schema with a new migration (docs/database/migrations.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        // SupportDepartment
        Schema::create('support_departments', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('slug', 40)->unique();
            $table->string('name', 120);
            $table->string('email', 320)->nullable();
            $table->boolean('active')->default(true);
            $table->integer('sort')->default(0);
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE support_departments ALTER COLUMN "email" TYPE citext');

        // SlaPolicy
        Schema::create('sla_policies', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('name', 120);
            $table->enum('priority', ['low', 'normal', 'high', 'urgent'])->unique();
            $table->integer('first_response_minutes');
            $table->integer('resolution_minutes');
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE sla_policies ADD CONSTRAINT sla_policies_check_1 CHECK (first_response_minutes > 0)');
        DB::statement('ALTER TABLE sla_policies ADD CONSTRAINT sla_policies_check_2 CHECK (resolution_minutes >= first_response_minutes)');

        // Ticket
        Schema::create('tickets', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('number', 24)->unique();
            $table->foreignUlid('organization_id')->nullable()->constrained('organizations')->restrictOnDelete();
            $table->foreignUlid('opened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUlid('department_id')->constrained('support_departments')->restrictOnDelete();
            $table->foreignUlid('service_id')->nullable()->constrained('services')->restrictOnDelete();
            $table->string('subject', 200);
            $table->enum('status', ['open', 'awaiting_customer', 'awaiting_staff', 'on_hold', 'resolved', 'closed'])->default('open');
            $table->enum('priority', ['low', 'normal', 'high', 'urgent'])->default('normal');
            $table->enum('channel', ['portal', 'email', 'chat', 'phone', 'web_form'])->default('portal');
            $table->foreignUlid('assigned_to')->nullable()->constrained('staff_users')->nullOnDelete();
            $table->foreignUlid('sla_policy_id')->nullable()->constrained('sla_policies')->restrictOnDelete();
            $table->timestampTz('first_response_due_at')->nullable();
            $table->timestampTz('resolution_due_at')->nullable();
            $table->timestampTz('first_responded_at')->nullable();
            $table->timestampTz('resolved_at')->nullable();
            $table->timestampTz('closed_at')->nullable();
            $table->index(['status', 'priority']);
            $table->index(['organization_id']);
            $table->timestampsTz();
        });

        // TicketMessage
        Schema::create('ticket_messages', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('ticket_id')->constrained('tickets')->cascadeOnDelete();
            $table->nullableUlidMorphs('author');
            $table->text('body');
            $table->boolean('internal')->default(false);
            $table->timestampsTz();
        });

        // TicketAttachment
        Schema::create('ticket_attachments', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('ticket_message_id')->constrained('ticket_messages')->cascadeOnDelete();
            $table->string('disk', 32);
            $table->string('path', 500);
            $table->string('original_name', 255);
            $table->string('mime', 127);
            $table->bigInteger('size');
            $table->enum('scan_result', ['pending', 'clean', 'infected'])->default('pending');
            $table->timestampTz('scanned_at')->nullable();
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE ticket_attachments ADD CONSTRAINT ticket_attachments_check_1 CHECK (size > 0)');

        // CannedResponse
        Schema::create('canned_responses', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('department_id')->nullable()->constrained('support_departments')->cascadeOnDelete();
            $table->string('title', 160);
            $table->text('body');
            $table->foreignUlid('created_by')->constrained('staff_users')->restrictOnDelete();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('canned_responses');
        Schema::dropIfExists('ticket_attachments');
        Schema::dropIfExists('ticket_messages');
        Schema::dropIfExists('tickets');
        Schema::dropIfExists('sla_policies');
        Schema::dropIfExists('support_departments');
    }
};

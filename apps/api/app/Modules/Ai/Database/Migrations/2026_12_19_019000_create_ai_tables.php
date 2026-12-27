<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Ai module schema. Generated from tools/schema/spec.py for the initial release; from now on this
 * file is immutable once deployed. Change the schema with a new migration (docs/database/migrations.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        // AiConversation
        Schema::create('ai_conversations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->nullable()->constrained('organizations')->cascadeOnDelete();
            $table->foreignUlid('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->foreignUlid('staff_user_id')->nullable()->constrained('staff_users')->cascadeOnDelete();
            $table->enum('channel', ['portal', 'admin', 'website']);
            $table->enum('status', ['open', 'handed_off', 'closed'])->default('open');
            $table->string('model', 80);
            $table->string('title', 200)->nullable();
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE ai_conversations ADD CONSTRAINT ai_conversations_check_1 CHECK (num_nonnulls(user_id, staff_user_id) <= 1)');

        // AiMessage
        Schema::create('ai_messages', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('ai_conversation_id')->constrained('ai_conversations')->cascadeOnDelete();
            $table->enum('role', ['user', 'assistant', 'tool', 'system']);
            $table->text('content');
            $table->integer('tokens_in')->nullable();
            $table->integer('tokens_out')->nullable();
            $table->timestampsTz();
        });

        // AiToolCall
        Schema::create('ai_tool_calls', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('ai_message_id')->constrained('ai_messages')->cascadeOnDelete();
            $table->string('tool', 80);
            $table->jsonb('arguments');
            $table->jsonb('result')->nullable();
            $table->enum('status', ['proposed', 'confirmed', 'executed', 'rejected', 'failed'])->default('proposed');
            $table->boolean('requires_confirmation')->default(true);
            $table->nullableUlidMorphs('confirmed_by');
            $table->timestampTz('confirmed_at')->nullable();
            $table->timestampTz('executed_at')->nullable();
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE ai_tool_calls ADD CONSTRAINT ai_tool_calls_check_1 CHECK (status <> \'executed\' OR NOT requires_confirmation OR confirmed_at IS NOT NULL)');

        // AiFeedback
        Schema::create('ai_feedback', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('ai_message_id')->constrained('ai_messages')->cascadeOnDelete();
            $table->smallInteger('rating');
            $table->text('comment')->nullable();
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE ai_feedback ADD CONSTRAINT ai_feedback_check_1 CHECK (rating IN (-1, 1))');
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_feedback');
        Schema::dropIfExists('ai_tool_calls');
        Schema::dropIfExists('ai_messages');
        Schema::dropIfExists('ai_conversations');
    }
};

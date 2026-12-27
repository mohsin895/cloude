<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/* Cross-module platform tables: audit trail (append-only), transactional outbox, idempotency keys. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('event', 120);
            $table->nullableUlidMorphs('actor');
            $table->string('auditable_type')->nullable();
            $table->string('auditable_id', 64)->nullable();
            $table->jsonb('old_values')->nullable();
            $table->jsonb('new_values')->nullable();
            $table->jsonb('context')->nullable();
            $table->ipAddress('ip')->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->string('request_id', 64)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['auditable_type', 'auditable_id']);
            $table->index(['event', 'created_at']);
        });
        DB::statement("SELECT nelsis_make_append_only('audit_logs')");

        Schema::create('outbox_events', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('type', 120);
            $table->string('aggregate_type');
            $table->string('aggregate_id', 64);
            $table->jsonb('payload');
            $table->timestampTz('available_at');
            $table->timestampTz('published_at')->nullable();
            $table->smallInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestampsTz();
        });
        DB::statement('CREATE INDEX outbox_events_unpublished_idx ON outbox_events (available_at) WHERE published_at IS NULL');

        Schema::create('idempotency_keys', function (Blueprint $table) {
            $table->id();
            $table->string('scope', 120);
            $table->string('key', 120);
            $table->char('request_hash', 64);
            $table->enum('status', ['processing', 'completed']);
            $table->smallInteger('response_status')->nullable();
            $table->longText('response_body')->nullable();
            $table->timestampTz('expires_at')->index();
            $table->timestampsTz();
            $table->unique(['scope', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('idempotency_keys');
        Schema::dropIfExists('outbox_events');
        Schema::dropIfExists('audit_logs');
    }
};

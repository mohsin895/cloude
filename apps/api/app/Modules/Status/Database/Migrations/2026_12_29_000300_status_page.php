<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Phase 14, service status page. Status is declared by staff through incidents and maintenance windows;
 * a component with no open incident reads "operational" only because nothing has been reported.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('status_components', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('slug', 60)->unique();
            $table->string('name', 120);
            $table->string('group_name', 80)->nullable();
            $table->string('description', 300)->nullable();
            $table->integer('sort')->default(0);
            $table->boolean('visible')->default(true);
            $table->timestampsTz();
        });

        Schema::create('status_incidents', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('title', 200);
            $table->enum('kind', ['incident', 'maintenance'])->default('incident');
            $table->enum('status', ['investigating', 'identified', 'monitoring', 'resolved', 'scheduled', 'in_progress', 'completed'])->default('investigating');
            $table->enum('impact', ['none', 'minor', 'major', 'critical'])->default('minor');
            $table->boolean('published')->default(false);
            $table->timestampTz('started_at');
            $table->timestampTz('scheduled_end_at')->nullable();
            $table->timestampTz('resolved_at')->nullable();
            $table->foreignUlid('created_by')->nullable()->constrained('staff_users')->nullOnDelete();
            $table->timestampTz('subscribers_notified_at')->nullable();
            $table->index(['published', 'status']);
            $table->index(['started_at']);
            $table->timestampsTz();
        });

        Schema::create('status_incident_updates', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('incident_id')->constrained('status_incidents')->cascadeOnDelete();
            $table->string('status', 20);
            $table->text('body');
            $table->foreignUlid('created_by')->nullable()->constrained('staff_users')->nullOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['incident_id', 'created_at']);
        });

        Schema::create('status_incident_components', function (Blueprint $table) {
            $table->foreignUlid('incident_id')->constrained('status_incidents')->cascadeOnDelete();
            $table->foreignUlid('component_id')->constrained('status_components')->cascadeOnDelete();
            $table->enum('impact', ['none', 'degraded', 'partial_outage', 'major_outage', 'maintenance'])->default('degraded');
            $table->primary(['incident_id', 'component_id']);
        });

        Schema::create('status_subscribers', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('email', 320)->unique();
            $table->char('confirm_token_hash', 64)->unique();
            $table->char('unsubscribe_token_hash', 64)->unique();
            $table->timestampTz('confirmed_at')->nullable();
            $table->timestampTz('unsubscribed_at')->nullable();
            $table->string('signup_ip', 45)->nullable();
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE status_subscribers ALTER COLUMN "email" TYPE citext');
    }

    public function down(): void
    {
        Schema::dropIfExists('status_subscribers');
        Schema::dropIfExists('status_incident_components');
        Schema::dropIfExists('status_incident_updates');
        Schema::dropIfExists('status_incidents');
        Schema::dropIfExists('status_components');
    }
};

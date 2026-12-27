<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/* Phase 15: AI copilot. Providers and models are configuration, credentials are encrypted and never returned, every model
   call is metered in decimal money, prompts are versioned, and every tool call and proposed action is auditable. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_providers', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('slug', 40)->unique();
            $table->string('label', 120);
            $table->string('kind', 24);                       // anthropic, openai_compatible, scripted (non-production only)
            $table->string('base_url', 300)->nullable();
            $table->text('credentials')->nullable();          // encrypted:array, write-only
            $table->boolean('enabled')->default(false);       // cannot be enabled until a live connection test has passed
            $table->timestampTz('tested_at')->nullable();
            $table->boolean('test_ok')->nullable();
            $table->string('test_note', 300)->nullable();
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE ai_providers ADD CONSTRAINT ai_providers_kind_check CHECK (kind IN ('anthropic','openai_compatible','scripted'))");

        Schema::create('ai_models', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('provider_id')->constrained('ai_providers')->cascadeOnDelete();
            $table->string('model', 120);                     // the provider's own model name
            $table->string('label', 120);
            $table->char('currency', 3)->default('USD');
            $table->decimal('input_per_million', 19, 6);      // price per 1,000,000 input tokens, set from the provider's price list
            $table->decimal('output_per_million', 19, 6);
            $table->integer('max_output_tokens')->default(1024);
            $table->integer('context_tokens')->default(32000);
            $table->decimal('temperature', 3, 2)->default(0.20);
            $table->boolean('enabled')->default(true);
            $table->timestampsTz();
            $table->unique(['provider_id', 'model']);
        });

        // Which model serves each audience. Absent assignment = that audience has no AI.
        Schema::create('ai_assignments', function (Blueprint $table) {
            $table->string('audience', 16)->primary();        // customer, admin, infra
            $table->foreignUlid('model_id')->constrained('ai_models')->cascadeOnDelete();
            $table->boolean('enabled')->default(true);
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE ai_assignments ADD CONSTRAINT ai_assignments_audience_check CHECK (audience IN ('customer','admin','infra'))");

        Schema::create('ai_prompts', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('key', 60);
            $table->integer('version');
            $table->string('title', 160);
            $table->text('body');
            $table->string('status', 12)->default('draft');   // draft, active, archived
            $table->foreignUlid('created_by')->nullable()->constrained('staff_users')->nullOnDelete();
            $table->timestampsTz();
            $table->unique(['key', 'version']);
        });
        DB::statement("ALTER TABLE ai_prompts ADD CONSTRAINT ai_prompts_status_check CHECK (status IN ('draft','active','archived'))");
        DB::statement("CREATE UNIQUE INDEX ai_prompts_one_active ON ai_prompts (key) WHERE status = 'active'");

        Schema::create('ai_usage', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->timestampTz('occurred_at')->useCurrent();
            $table->string('audience', 16);
            $table->string('feature', 40);
            $table->foreignUlid('organization_id')->nullable()->constrained('organizations')->nullOnDelete();
            $table->string('actor_type', 20)->nullable();
            $table->string('actor_id', 26)->nullable();
            $table->foreignUlid('conversation_id')->nullable()->constrained('ai_conversations')->nullOnDelete();
            $table->foreignUlid('model_id')->nullable()->constrained('ai_models')->nullOnDelete();
            $table->string('model_name', 120)->nullable();
            $table->integer('tokens_in')->default(0);
            $table->integer('tokens_out')->default(0);
            $table->decimal('cost', 19, 6)->default(0);
            $table->char('currency', 3)->default('USD');
            $table->string('status', 12)->default('ok');      // ok, error, blocked
            $table->string('error_code', 60)->nullable();
            $table->integer('latency_ms')->nullable();
            $table->string('prompt_key', 60)->nullable();
            $table->integer('prompt_version')->nullable();
            $table->index(['organization_id', 'occurred_at']);
            $table->index(['actor_type', 'actor_id', 'occurred_at']);
            $table->index(['occurred_at']);
        });

        // Limits: scope global / audience / organization / actor, per day or month. Any set maximum is enforced.
        Schema::create('ai_limits', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('scope', 16);                      // global, audience, organization, actor
            $table->string('scope_key', 40)->default('');     // audience name, organization id, actor id; empty for global
            $table->string('period', 8);                      // day, month
            $table->integer('max_requests')->nullable();
            $table->bigInteger('max_tokens')->nullable();
            $table->decimal('max_cost', 19, 6)->nullable();   // in the reporting currency of the models (USD by default)
            $table->timestampsTz();
            $table->unique(['scope', 'scope_key', 'period']);
        });
        DB::statement("ALTER TABLE ai_limits ADD CONSTRAINT ai_limits_scope_check CHECK (scope IN ('global','audience','organization','actor'))");
        DB::statement("ALTER TABLE ai_limits ADD CONSTRAINT ai_limits_period_check CHECK (period IN ('day','month'))");

        // Which proposed actions may ever be executed once a human has approved them. Everything starts disabled except
        // the customer's own ticket draft, which only creates a ticket that the customer has read and confirmed.
        Schema::create('ai_execution_policies', function (Blueprint $table) {
            $table->string('action', 40)->primary();
            $table->boolean('enabled')->default(false);
            $table->string('approver', 12);                   // customer (the requesting user) or staff
            $table->string('staff_permission', 60)->nullable();
            $table->integer('max_per_day')->default(20);
            $table->timestampsTz();
        });

        Schema::create('ai_insights', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('kind', 32);
            $table->string('audience', 16);
            $table->string('scope', 80)->nullable();
            $table->jsonb('metrics');                         // computed from the database, never written by a model
            $table->text('summary')->nullable();              // model-written narration of the metrics, absent when no model ran
            $table->string('model_name', 120)->nullable();
            $table->decimal('cost', 19, 6)->default(0);
            $table->foreignUlid('created_by')->nullable()->constrained('staff_users')->nullOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['kind', 'created_at']);
        });

        // Existing conversation / message / tool-call tables gain what governance needs.
        Schema::table('ai_conversations', function (Blueprint $table) {
            $table->string('audience', 16)->default('customer');
            $table->string('prompt_key', 60)->nullable();
            $table->integer('prompt_version')->nullable();
        });
        Schema::table('ai_messages', function (Blueprint $table) {
            $table->integer('redactions')->default(0);
            $table->jsonb('sources')->nullable();             // knowledge-base articles the answer was grounded in
        });
        Schema::table('ai_tool_calls', function (Blueprint $table) {
            $table->string('risk', 12)->default('read');      // read, proposal
            $table->string('action', 40)->nullable();         // for proposals: the whitelisted action kind
            $table->foreignUlid('organization_id')->nullable()->constrained('organizations')->nullOnDelete();
            $table->timestampTz('expires_at')->nullable();
            $table->string('decision_note', 300)->nullable();
            $table->string('error_code', 60)->nullable();
            $table->integer('duration_ms')->nullable();
        });
        DB::statement("ALTER TABLE ai_tool_calls ADD CONSTRAINT ai_tool_calls_risk_check CHECK (risk IN ('read','proposal'))");
        // Server-side guarantee, independent of application code: a proposal can only run after a recorded human decision.
        DB::statement("ALTER TABLE ai_tool_calls ADD CONSTRAINT ai_tool_calls_proposal_approved CHECK (risk <> 'proposal' OR status NOT IN ('executed') OR confirmed_at IS NOT NULL)");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE ai_tool_calls DROP CONSTRAINT IF EXISTS ai_tool_calls_proposal_approved');
        DB::statement('ALTER TABLE ai_tool_calls DROP CONSTRAINT IF EXISTS ai_tool_calls_risk_check');
        Schema::table('ai_tool_calls', function (Blueprint $table) {
            $table->dropConstrainedForeignId('organization_id');
            $table->dropColumn(['risk', 'action', 'expires_at', 'decision_note', 'error_code', 'duration_ms']);
        });
        Schema::table('ai_messages', function (Blueprint $table) {
            $table->dropColumn(['redactions', 'sources']);
        });
        Schema::table('ai_conversations', function (Blueprint $table) {
            $table->dropColumn(['audience', 'prompt_key', 'prompt_version']);
        });
        Schema::dropIfExists('ai_insights');
        Schema::dropIfExists('ai_execution_policies');
        Schema::dropIfExists('ai_limits');
        Schema::dropIfExists('ai_usage');
        Schema::dropIfExists('ai_prompts');
        Schema::dropIfExists('ai_assignments');
        Schema::dropIfExists('ai_models');
        Schema::dropIfExists('ai_providers');
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Marketing module schema. Generated from tools/schema/spec.py for the initial release; from now on this
 * file is immutable once deployed. Change the schema with a new migration (docs/database/migrations.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        // Lead
        Schema::create('leads', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('reference', 32)->unique();
            $table->string('name', 120);
            $table->string('email', 320);
            $table->string('company', 160)->nullable();
            $table->enum('topic', ['sales', 'enterprise', 'support', 'billing', 'partnership', 'abuse']);
            $table->text('message');
            $table->enum('status', ['new', 'contacted', 'qualified', 'won', 'lost', 'spam'])->default('new');
            $table->ipAddress('source_ip')->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->jsonb('utm')->nullable();
            $table->foreignUlid('assigned_to')->nullable()->constrained('staff_users')->nullOnDelete();
            $table->foreignUlid('ticket_id')->nullable()->constrained('tickets')->nullOnDelete();
            $table->index(['status', 'topic']);
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE leads ALTER COLUMN "email" TYPE citext');

        // Campaign
        Schema::create('campaigns', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('slug', 80)->unique();
            $table->string('name', 160);
            $table->string('channel', 40);
            $table->timestampTz('starts_at')->nullable();
            $table->timestampTz('ends_at')->nullable();
            $table->currencyCode('currency')->nullable();
            $table->money('budget')->nullable();
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE campaigns ADD CONSTRAINT campaigns_budget_non_negative CHECK ("budget" >= 0)');
        DB::statement('ALTER TABLE campaigns ADD CONSTRAINT campaigns_check_1 CHECK (budget IS NULL OR currency IS NOT NULL)');

        // AttributionTouch · append-only (UPDATE/DELETE blocked by trigger)
        Schema::create('attribution_touches', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->nullable()->constrained('organizations')->cascadeOnDelete();
            $table->foreignUlid('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->foreignUlid('campaign_id')->nullable()->constrained('campaigns')->nullOnDelete();
            $table->string('utm_source', 120)->nullable();
            $table->string('utm_medium', 120)->nullable();
            $table->string('utm_campaign', 120)->nullable();
            $table->string('utm_term', 120)->nullable();
            $table->string('utm_content', 120)->nullable();
            $table->string('landing_path', 500)->nullable();
            $table->string('referrer', 500)->nullable();
            $table->timestampTz('occurred_at');
            $table->timestampsTz();
        });
        DB::statement('SELECT nelsis_make_append_only(\'attribution_touches\')');

        // NewsletterSubscription
        Schema::create('newsletter_subscriptions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('email', 320)->unique();
            $table->enum('status', ['pending', 'subscribed', 'unsubscribed'])->default('pending');
            $table->timestampTz('consent_at');
            $table->timestampTz('confirmed_at')->nullable();
            $table->timestampTz('unsubscribed_at')->nullable();
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE newsletter_subscriptions ALTER COLUMN "email" TYPE citext');
    }

    public function down(): void
    {
        Schema::dropIfExists('newsletter_subscriptions');
        Schema::dropIfExists('attribution_touches');
        Schema::dropIfExists('campaigns');
        Schema::dropIfExists('leads');
    }
};

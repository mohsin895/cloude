<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Subscriptions module schema. Generated from tools/schema/spec.py for the initial release; from now on this
 * file is immutable once deployed. Change the schema with a new migration (docs/database/migrations.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        // Subscription
        Schema::create('subscriptions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('service_id')->unique()->constrained('services')->restrictOnDelete();
            $table->foreignUlid('organization_id')->constrained('organizations')->restrictOnDelete();
            $table->foreignUlid('plan_price_id')->constrained('plan_prices')->restrictOnDelete();
            $table->enum('cycle', ['hourly', 'monthly', 'quarterly', 'semiannual', 'annual', 'biennial', 'triennial']);
            $table->currencyCode('currency');
            $table->money('amount');
            $table->enum('status', ['trialing', 'active', 'past_due', 'suspended', 'cancelled', 'expired'])->default('active');
            $table->timestampTz('current_period_start');
            $table->timestampTz('current_period_end');
            $table->timestampTz('next_due_at');
            $table->boolean('auto_renew')->default(true);
            $table->timestampTz('cancel_at')->nullable();
            $table->timestampTz('cancelled_at')->nullable();
            $table->index(['status', 'next_due_at']);
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE subscriptions ADD CONSTRAINT subscriptions_amount_non_negative CHECK ("amount" >= 0)');
        DB::statement('ALTER TABLE subscriptions ADD CONSTRAINT subscriptions_check_1 CHECK (current_period_end > current_period_start)');

        // SubscriptionEvent · append-only (UPDATE/DELETE blocked by trigger)
        Schema::create('subscription_events', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('subscription_id')->constrained('subscriptions')->cascadeOnDelete();
            $table->string('type', 64);
            $table->jsonb('payload')->nullable();
            $table->timestampsTz();
        });
        DB::statement('SELECT nelsis_make_append_only(\'subscription_events\')');
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_events');
        Schema::dropIfExists('subscriptions');
    }
};

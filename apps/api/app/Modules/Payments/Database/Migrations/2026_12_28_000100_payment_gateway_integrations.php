<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Phase 13: what the payment engine needs to run real providers safely.
 *  - payment_gateways: health state (so a failing provider is taken off checkout and comes back by itself),
 *    and the two facts that gate switching to live mode (a verified sandbox payment, when live was turned on).
 *  - payments: which mode took the payment, provider-side identifiers (session/order ids), the last status
 *    the provider reported, and how many times we have asked.
 *  - refunds: idempotency key, provider status/response, attempts and a review flag for unclear results.
 *  - gateway_webhook_events: the event type, the payment it resolved to and the provider's own mode flag.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_gateways', function (Blueprint $table) {
            $table->timestampTz('integration_verified_at')->nullable();
            $table->timestampTz('live_enabled_at')->nullable();
            $table->string('health_status', 16)->default('unknown');
            $table->timestampTz('health_checked_at')->nullable();
            $table->text('health_detail')->nullable();
            $table->unsignedSmallInteger('health_failures')->default(0);
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->boolean('livemode')->default(false);
            $table->jsonb('provider_data')->nullable();
            $table->string('provider_status', 60)->nullable();
            $table->timestampTz('provider_checked_at')->nullable();
            $table->unsignedSmallInteger('reconcile_attempts')->default(0);
            $table->index(['status', 'created_at']);
            $table->index(['needs_review', 'created_at']);
        });

        Schema::table('refunds', function (Blueprint $table) {
            $table->string('idempotency_key', 120)->nullable()->unique();
            $table->string('gateway_status', 60)->nullable();
            $table->jsonb('gateway_response')->nullable();
            $table->text('failure_reason')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->boolean('needs_review')->default(false);
        });

        Schema::table('gateway_webhook_events', function (Blueprint $table) {
            $table->string('event_type', 100)->nullable();
            $table->foreignUlid('payment_id')->nullable()->constrained('payments')->nullOnDelete();
            $table->boolean('livemode')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('gateway_webhook_events', function (Blueprint $table) {
            $table->dropConstrainedForeignId('payment_id');
            $table->dropColumn(['event_type', 'livemode']);
        });
        Schema::table('refunds', function (Blueprint $table) {
            $table->dropColumn(['idempotency_key', 'gateway_status', 'gateway_response', 'failure_reason', 'attempts', 'needs_review']);
        });
        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex(['status', 'created_at']);
            $table->dropIndex(['needs_review', 'created_at']);
            $table->dropColumn(['livemode', 'provider_data', 'provider_status', 'provider_checked_at', 'reconcile_attempts']);
        });
        Schema::table('payment_gateways', function (Blueprint $table) {
            $table->dropColumn(['integration_verified_at', 'live_enabled_at', 'health_status', 'health_checked_at', 'health_detail', 'health_failures']);
        });
    }
};

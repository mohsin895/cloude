<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Server-side advertising conversions (Phase 18). `orders.tracking` keeps what the visitor agreed to at checkout and the browser identifiers
 * (GA client id, Meta fbp/fbc) needed to match the sale to a click; it never holds an email or phone. `ad_conversions` is the outbox: one row
 * per destination and event, unique on (destination, event_id) so a retry or a duplicate payment callback cannot report the same sale twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->jsonb('tracking')->nullable();
        });
        Schema::create('ad_conversions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('destination', 16);                    // ga4 | meta
            $table->string('event_name', 40);
            $table->string('event_id', 80);
            $table->foreignUlid('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->string('status', 16)->default('pending');     // pending | sent | failed | skipped
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedSmallInteger('response_code')->nullable();
            $table->string('last_error', 300)->nullable();
            $table->jsonb('consent');                              // what the visitor agreed to when the sale happened
            $table->boolean('sandbox')->default(true);             // sent to a validation/test endpoint, not counted by the platform
            $table->timestampTz('sent_at')->nullable();
            $table->timestampsTz();
            $table->unique(['destination', 'event_id']);
            $table->index('order_id');
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_conversions');
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('tracking');
        });
    }
};

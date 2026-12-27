<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Wallets module schema. Generated from tools/schema/spec.py for the initial release; from now on this
 * file is immutable once deployed. Change the schema with a new migration (docs/database/migrations.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        // Wallet
        Schema::create('wallets', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained('organizations')->restrictOnDelete();
            $table->currencyCode('currency');
            $table->money('balance')->default('0');
            $table->enum('status', ['active', 'frozen'])->default('active');
            $table->unique(['organization_id', 'currency']);
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wallets');
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Providers module schema. Generated from tools/schema/spec.py for the initial release; from now on this
 * file is immutable once deployed. Change the schema with a new migration (docs/database/migrations.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        // Provider
        Schema::create('providers', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('adapter', 64)->unique();
            $table->string('name', 120);
            $table->enum('type', ['manual', 'hosting_panel', 'virtualization', 'cloud', 'dedicated', 'registrar', 'email', 'ssl', 'cdn', 'backup']);
            $table->enum('status', ['active', 'disabled'])->default('active');
            $table->timestampsTz();
        });

        // ProviderAccount
        Schema::create('provider_accounts', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('provider_id')->constrained('providers')->restrictOnDelete();
            $table->string('label', 120);
            $table->string('endpoint', 255)->nullable();
            $table->text('credentials')->nullable();
            $table->jsonb('capabilities')->nullable();
            $table->enum('status', ['active', 'disabled', 'error'])->default('active');
            $table->timestampTz('last_health_at')->nullable();
            $table->text('last_health_message')->nullable();
            $table->timestampsTz();
        });

        // Location
        Schema::create('locations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('code', 16)->unique();
            $table->string('city', 120);
            $table->countryCode('country_code');
            $table->enum('region', ['asia', 'europe', 'north-america', 'south-america', 'oceania', 'africa', 'middle-east']);
            $table->decimal('lat', 9, 6);
            $table->decimal('lon', 9, 6);
            $table->enum('status', ['live', 'coming_soon', 'retired'])->default('coming_soon');
            $table->integer('sort')->default(0);
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE locations ADD CONSTRAINT locations_check_1 CHECK (lat BETWEEN -90 AND 90)');
        DB::statement('ALTER TABLE locations ADD CONSTRAINT locations_check_2 CHECK (lon BETWEEN -180 AND 180)');

        // pivot
        Schema::create('provider_account_location', function (Blueprint $table) {
            $table->foreignUlid('provider_account_id')->constrained('provider_accounts')->cascadeOnDelete();
            $table->foreignUlid('location_id')->constrained('locations')->cascadeOnDelete();
            $table->primary(['provider_account_id', 'location_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('provider_account_location');
        Schema::dropIfExists('locations');
        Schema::dropIfExists('provider_accounts');
        Schema::dropIfExists('providers');
    }
};

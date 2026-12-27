<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/* ISO reference data. Rows are loaded by ReferenceDataSeeder in every environment. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('currencies', function (Blueprint $table) {
            $table->char('code', 3)->primary();
            $table->string('name', 80);
            $table->smallInteger('minor_unit');
            $table->string('symbol', 8)->nullable();
            $table->boolean('enabled')->default(false);
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE currencies ADD CONSTRAINT currencies_code_format CHECK (code ~ '^[A-Z]{3}$')");
        DB::statement('ALTER TABLE currencies ADD CONSTRAINT currencies_minor_unit_range CHECK (minor_unit BETWEEN 0 AND 4)');

        Schema::create('countries', function (Blueprint $table) {
            $table->char('code', 2)->primary();
            $table->char('alpha3', 3)->unique();
            $table->string('name', 120);
            $table->char('default_currency', 3)->nullable();
            $table->foreign('default_currency')->references('code')->on('currencies')->restrictOnDelete()->cascadeOnUpdate();
            $table->boolean('sanctioned')->default(false);
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE countries ADD CONSTRAINT countries_code_format CHECK (code ~ '^[A-Z]{2}$')");
    }

    public function down(): void
    {
        Schema::dropIfExists('countries');
        Schema::dropIfExists('currencies');
    }
};

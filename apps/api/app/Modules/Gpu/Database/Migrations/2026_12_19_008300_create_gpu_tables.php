<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Gpu module schema. Generated from tools/schema/spec.py for the initial release; from now on this
 * file is immutable once deployed. Change the schema with a new migration (docs/database/migrations.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        // GpuModel
        Schema::create('gpu_models', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('slug', 80)->unique();
            $table->string('vendor', 60);
            $table->string('name', 120);
            $table->smallInteger('memory_gb');
            $table->boolean('active')->default(true);
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE gpu_models ADD CONSTRAINT gpu_models_check_1 CHECK (memory_gb > 0)');

        // GpuAllocation
        Schema::create('gpu_allocations', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('server_id')->constrained('servers')->cascadeOnDelete();
            $table->foreignUlid('gpu_model_id')->constrained('gpu_models')->restrictOnDelete();
            $table->smallInteger('count');
            $table->unique(['server_id', 'gpu_model_id']);
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE gpu_allocations ADD CONSTRAINT gpu_allocations_check_1 CHECK (count > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('gpu_allocations');
        Schema::dropIfExists('gpu_models');
    }
};

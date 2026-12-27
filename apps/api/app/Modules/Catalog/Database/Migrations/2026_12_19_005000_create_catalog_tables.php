<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Catalog module schema. Generated from tools/schema/spec.py for the initial release; from now on this
 * file is immutable once deployed. Change the schema with a new migration (docs/database/migrations.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        // ProductGroup
        Schema::create('product_groups', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('slug', 80)->unique();
            $table->string('name', 120);
            $table->text('description')->nullable();
            $table->integer('sort')->default(0);
            $table->boolean('visible')->default(true);
            $table->timestampsTz();
        });

        // Product
        Schema::create('products', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('product_group_id')->nullable()->constrained('product_groups')->nullOnDelete();
            $table->string('slug', 80)->unique();
            $table->string('name', 120);
            $table->enum('kind', ['hosting', 'server', 'domain', 'email', 'addon', 'service']);
            $table->string('summary', 300);
            $table->text('description')->nullable();
            $table->enum('status', ['draft', 'active', 'retired'])->default('draft');
            $table->boolean('requires_domain')->default(false);
            $table->string('provisioning_type', 40)->nullable();
            $table->integer('sort')->default(0);
            $table->timestampsTz();
        });

        // Plan
        Schema::create('plans', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('product_id')->constrained('products')->restrictOnDelete();
            $table->string('slug', 80);
            $table->string('name', 120);
            $table->string('tagline', 160)->nullable();
            $table->boolean('featured')->default(false);
            $table->enum('availability', ['available', 'limited', 'sold_out', 'quote'])->default('available');
            $table->jsonb('specs');
            $table->jsonb('features');
            $table->enum('status', ['draft', 'active', 'retired'])->default('draft');
            $table->integer('sort')->default(0);
            $table->unique(['product_id', 'slug']);
            $table->timestampsTz();
        });

        // ConfigurableOption
        Schema::create('configurable_options', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('product_id')->constrained('products')->cascadeOnDelete();
            $table->string('key', 64);
            $table->string('label', 120);
            $table->enum('type', ['select', 'quantity', 'boolean']);
            $table->boolean('required')->default(false);
            $table->integer('sort')->default(0);
            $table->unique(['product_id', 'key']);
            $table->timestampsTz();
        });

        // ConfigurableOptionValue
        Schema::create('configurable_option_values', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('configurable_option_id')->constrained('configurable_options')->cascadeOnDelete();
            $table->string('value', 120);
            $table->string('label', 160);
            $table->integer('sort')->default(0);
            $table->unique(['configurable_option_id', 'value']);
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('configurable_option_values');
        Schema::dropIfExists('configurable_options');
        Schema::dropIfExists('plans');
        Schema::dropIfExists('products');
        Schema::dropIfExists('product_groups');
    }
};

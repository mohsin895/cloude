<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Hosting module schema. Generated from tools/schema/spec.py for the initial release; from now on this
 * file is immutable once deployed. Change the schema with a new migration (docs/database/migrations.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        // HostingAccount
        Schema::create('hosting_accounts', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('service_id')->unique()->constrained('services')->restrictOnDelete();
            $table->string('panel_username', 32);
            $table->string('primary_domain', 320);
            $table->string('server_ref', 120)->nullable();
            $table->string('package_ref', 120)->nullable();
            $table->integer('disk_limit_mb')->nullable();
            $table->bigInteger('bandwidth_limit_mb')->nullable();
            $table->jsonb('usage')->nullable();
            $table->timestampTz('usage_synced_at')->nullable();
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE hosting_accounts ALTER COLUMN "primary_domain" TYPE citext');
    }

    public function down(): void
    {
        Schema::dropIfExists('hosting_accounts');
    }
};

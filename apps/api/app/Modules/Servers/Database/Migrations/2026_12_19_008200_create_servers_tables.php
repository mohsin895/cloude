<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Servers module schema. Generated from tools/schema/spec.py for the initial release; from now on this
 * file is immutable once deployed. Change the schema with a new migration (docs/database/migrations.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        // OsTemplate
        Schema::create('os_templates', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('provider_account_id')->nullable()->constrained('provider_accounts')->cascadeOnDelete();
            $table->string('slug', 80);
            $table->string('name', 120);
            $table->enum('family', ['linux', 'windows', 'app']);
            $table->string('version', 40)->nullable();
            $table->boolean('active')->default(true);
            $table->unique(['provider_account_id', 'slug']);
            $table->timestampsTz();
        });

        // Server
        Schema::create('servers', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('service_id')->unique()->constrained('services')->restrictOnDelete();
            $table->string('hostname', 253);
            $table->foreignUlid('os_template_id')->nullable()->constrained('os_templates')->restrictOnDelete();
            $table->enum('virtualization', ['kvm', 'vds', 'dedicated']);
            $table->smallInteger('vcpu');
            $table->integer('ram_mb');
            $table->integer('disk_gb');
            $table->enum('power_state', ['running', 'stopped', 'unknown'])->default('unknown');
            $table->boolean('console_available')->default(false);
            $table->timestampTz('root_password_delivered_at')->nullable();
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE servers ADD CONSTRAINT servers_check_1 CHECK (vcpu > 0)');
        DB::statement('ALTER TABLE servers ADD CONSTRAINT servers_check_2 CHECK (ram_mb > 0)');
        DB::statement('ALTER TABLE servers ADD CONSTRAINT servers_check_3 CHECK (disk_gb > 0)');

        // ServerIpAddress
        Schema::create('server_ip_addresses', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('server_id')->constrained('servers')->cascadeOnDelete();
            $table->ipAddress('address')->unique();
            $table->smallInteger('version');
            $table->boolean('is_primary')->default(false);
            $table->string('rdns', 253)->nullable();
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE server_ip_addresses ADD CONSTRAINT server_ip_addresses_check_1 CHECK (version IN (4, 6))');
    }

    public function down(): void
    {
        Schema::dropIfExists('server_ip_addresses');
        Schema::dropIfExists('servers');
        Schema::dropIfExists('os_templates');
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Domains module schema. Generated from tools/schema/spec.py for the initial release; from now on this
 * file is immutable once deployed. Change the schema with a new migration (docs/database/migrations.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        // Tld
        Schema::create('tlds', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('tld', 63)->unique();
            $table->string('registry', 120)->nullable();
            $table->boolean('privacy_available')->default(false);
            $table->boolean('manual')->default(false);
            $table->smallInteger('min_years')->default(1);
            $table->smallInteger('max_years')->default(10);
            $table->boolean('active')->default(true);
            $table->integer('sort')->default(0);
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE tlds ADD CONSTRAINT tlds_check_1 CHECK (tld LIKE \'.%\')');
        DB::statement('ALTER TABLE tlds ADD CONSTRAINT tlds_check_2 CHECK (min_years >= 1 AND max_years >= min_years)');

        // TldPrice
        Schema::create('tld_prices', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('tld_id')->constrained('tlds')->cascadeOnDelete();
            $table->currencyCode('currency');
            $table->enum('action', ['register', 'renew', 'transfer', 'restore']);
            $table->smallInteger('years')->default(1);
            $table->money('amount');
            $table->money('cost')->nullable();
            $table->boolean('promo')->default(false);
            $table->unique(['tld_id', 'currency', 'action', 'years']);
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE tld_prices ADD CONSTRAINT tld_prices_amount_non_negative CHECK ("amount" >= 0)');
        DB::statement('ALTER TABLE tld_prices ADD CONSTRAINT tld_prices_cost_non_negative CHECK ("cost" >= 0)');

        // Domain
        Schema::create('domains', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('service_id')->unique()->constrained('services')->restrictOnDelete();
            $table->foreignUlid('organization_id')->constrained('organizations')->restrictOnDelete();
            $table->string('fqdn', 320)->unique();
            $table->foreignUlid('tld_id')->constrained('tlds')->restrictOnDelete();
            $table->string('registrar_ref', 120)->nullable();
            $table->enum('status', ['pending_registration', 'active', 'expiring', 'expired', 'redemption', 'pending_delete', 'transferred_out', 'pending_transfer_in'])->default('pending_registration');
            $table->timestampTz('registered_at')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->boolean('auto_renew')->default(true);
            $table->boolean('locked')->default(true);
            $table->boolean('privacy')->default(false);
            $table->jsonb('nameservers')->nullable();
            $table->index(['expires_at']);
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE domains ALTER COLUMN "fqdn" TYPE citext');

        // DomainContact
        Schema::create('domain_contacts', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('domain_id')->constrained('domains')->cascadeOnDelete();
            $table->enum('role', ['registrant', 'admin', 'tech', 'billing']);
            $table->string('name', 160);
            $table->string('organization', 200)->nullable();
            $table->string('email', 320);
            $table->string('phone', 32);
            $table->string('line1', 200);
            $table->string('city', 120);
            $table->string('region', 120)->nullable();
            $table->string('postal_code', 20)->nullable();
            $table->countryCode('country_code');
            $table->unique(['domain_id', 'role']);
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE domain_contacts ALTER COLUMN "email" TYPE citext');

        // DnsZone
        Schema::create('dns_zones', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained('organizations')->restrictOnDelete();
            $table->foreignUlid('domain_id')->nullable()->constrained('domains')->nullOnDelete();
            $table->string('name', 320)->unique();
            $table->foreignUlid('provider_account_id')->nullable()->constrained('provider_accounts')->restrictOnDelete();
            $table->enum('status', ['active', 'pending', 'disabled'])->default('pending');
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE dns_zones ALTER COLUMN "name" TYPE citext');

        // DnsRecord
        Schema::create('dns_records', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('dns_zone_id')->constrained('dns_zones')->cascadeOnDelete();
            $table->enum('type', ['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'NS', 'SRV', 'CAA']);
            $table->string('name', 255);
            $table->text('content');
            $table->integer('ttl')->default(3600);
            $table->integer('priority')->nullable();
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE dns_records ADD CONSTRAINT dns_records_check_1 CHECK (ttl BETWEEN 60 AND 604800)');
    }

    public function down(): void
    {
        Schema::dropIfExists('dns_records');
        Schema::dropIfExists('dns_zones');
        Schema::dropIfExists('domain_contacts');
        Schema::dropIfExists('domains');
        Schema::dropIfExists('tld_prices');
        Schema::dropIfExists('tlds');
    }
};

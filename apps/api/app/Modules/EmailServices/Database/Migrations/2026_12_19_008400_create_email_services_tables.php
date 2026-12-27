<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * EmailServices module schema. Generated from tools/schema/spec.py for the initial release; from now on this
 * file is immutable once deployed. Change the schema with a new migration (docs/database/migrations.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        // MailDomain
        Schema::create('mail_domains', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('service_id')->constrained('services')->restrictOnDelete();
            $table->foreignUlid('organization_id')->constrained('organizations')->restrictOnDelete();
            $table->string('domain', 320)->unique();
            $table->string('dkim_selector', 63)->nullable();
            $table->text('dkim_public_key')->nullable();
            $table->enum('spf_status', ['unknown', 'ok', 'missing', 'invalid'])->default('unknown');
            $table->enum('dkim_status', ['unknown', 'ok', 'missing', 'invalid'])->default('unknown');
            $table->enum('dmarc_status', ['unknown', 'ok', 'missing', 'invalid'])->default('unknown');
            $table->timestampTz('verified_at')->nullable();
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE mail_domains ALTER COLUMN "domain" TYPE citext');

        // Mailbox
        Schema::create('mailboxes', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('mail_domain_id')->constrained('mail_domains')->cascadeOnDelete();
            $table->string('local_part', 320);
            $table->integer('quota_mb');
            $table->enum('status', ['active', 'suspended'])->default('active');
            $table->unique(['mail_domain_id', 'local_part']);
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE mailboxes ALTER COLUMN "local_part" TYPE citext');
        DB::statement('ALTER TABLE mailboxes ADD CONSTRAINT mailboxes_check_1 CHECK (quota_mb > 0)');

        // MailAlias
        Schema::create('mail_aliases', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('mail_domain_id')->constrained('mail_domains')->cascadeOnDelete();
            $table->string('source', 320);
            $table->jsonb('destinations');
            $table->unique(['mail_domain_id', 'source']);
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE mail_aliases ALTER COLUMN "source" TYPE citext');
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_aliases');
        Schema::dropIfExists('mailboxes');
        Schema::dropIfExists('mail_domains');
    }
};

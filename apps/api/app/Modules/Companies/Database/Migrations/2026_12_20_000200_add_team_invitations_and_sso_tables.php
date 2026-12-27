<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Phase 04 — organisations:
 *  - invitation lifecycle columns (revocation, resend tracking, acceptance)
 *  - SSO architecture: verified email domains and per-organisation SSO connections (OIDC / SAML).
 *    No connection can be activated until a protocol adapter is implemented and reviewed; see
 *    docs/security/identity-and-access.md §7.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organization_invitations', function (Blueprint $t) {
            $t->foreignUlid('accepted_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestampTz('revoked_at')->nullable();
            $t->timestampTz('last_sent_at')->nullable();
            $t->smallInteger('send_count')->default(1);
        });
        // At most one open invitation per organisation and email.
        DB::statement('CREATE UNIQUE INDEX organization_invitations_open_unique ON organization_invitations (organization_id, email) WHERE accepted_at IS NULL AND revoked_at IS NULL');

        Schema::create('organization_domains', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->constrained('organizations')->cascadeOnDelete();
            $t->string('domain', 253);
            $t->string('verification_token', 64);
            $t->timestampTz('verified_at')->nullable();
            $t->timestampsTz();
        });
        DB::statement('ALTER TABLE organization_domains ALTER COLUMN domain TYPE citext');
        // A domain can be verified by only one organisation.
        DB::statement('CREATE UNIQUE INDEX organization_domains_verified_unique ON organization_domains (domain) WHERE verified_at IS NOT NULL');

        Schema::create('organization_sso_connections', function (Blueprint $t) {
            $t->ulid('id')->primary();
            $t->foreignUlid('organization_id')->unique()->constrained('organizations')->cascadeOnDelete();
            $t->enum('protocol', ['oidc', 'saml']);
            $t->enum('status', ['draft', 'testing', 'active', 'disabled'])->default('draft');
            $t->string('display_name', 120);
            $t->string('oidc_issuer', 500)->nullable();
            $t->string('oidc_client_id', 255)->nullable();
            $t->text('oidc_client_secret')->nullable(); // encrypted cast
            $t->string('saml_entity_id', 500)->nullable();
            $t->string('saml_sso_url', 500)->nullable();
            $t->text('saml_x509_certificate')->nullable();
            $t->boolean('enforced')->default(false);
            $t->boolean('jit_provisioning')->default(false);
            $t->foreignUlid('default_role_id')->nullable()->constrained('roles')->restrictOnDelete();
            $t->timestampsTz();
        });
        DB::statement("ALTER TABLE organization_sso_connections ADD CONSTRAINT sso_enforced_requires_active CHECK (NOT enforced OR status = 'active')");
        DB::statement("ALTER TABLE organization_sso_connections ADD CONSTRAINT sso_oidc_fields CHECK (protocol <> 'oidc' OR status = 'draft' OR (oidc_issuer IS NOT NULL AND oidc_client_id IS NOT NULL))");
        DB::statement("ALTER TABLE organization_sso_connections ADD CONSTRAINT sso_saml_fields CHECK (protocol <> 'saml' OR status = 'draft' OR (saml_entity_id IS NOT NULL AND saml_sso_url IS NOT NULL AND saml_x509_certificate IS NOT NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists('organization_sso_connections');
        Schema::dropIfExists('organization_domains');
        DB::statement('DROP INDEX IF EXISTS organization_invitations_open_unique');
        Schema::table('organization_invitations', function (Blueprint $t) {
            $t->dropConstrainedForeignId('accepted_by');
            $t->dropColumn(['revoked_at', 'last_sent_at', 'send_count']);
        });
    }
};

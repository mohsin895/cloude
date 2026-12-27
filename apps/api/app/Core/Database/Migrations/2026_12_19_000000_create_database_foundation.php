<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Extensions and shared SQL functions used by later migrations.
 *  - citext: case-insensitive email/domain columns (trusted extension; the database owner can create it).
 *  - nelsis_make_append_only(table): installs triggers that reject UPDATE, DELETE and TRUNCATE.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE EXTENSION IF NOT EXISTS citext');

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION nelsis_forbid_mutation() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'Table % is append-only: % is not allowed', TG_TABLE_NAME, TG_OP
                    USING ERRCODE = 'restrict_violation';
            END $$;

            CREATE OR REPLACE FUNCTION nelsis_make_append_only(target regclass) RETURNS void LANGUAGE plpgsql AS $$
            DECLARE t text := target::text;
            BEGIN
                EXECUTE format('CREATE TRIGGER %I BEFORE UPDATE OR DELETE ON %s FOR EACH ROW EXECUTE FUNCTION nelsis_forbid_mutation()', t || '_append_only_row', t);
                EXECUTE format('CREATE TRIGGER %I BEFORE TRUNCATE ON %s FOR EACH STATEMENT EXECUTE FUNCTION nelsis_forbid_mutation()', t || '_append_only_truncate', t);
            END $$;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP FUNCTION IF EXISTS nelsis_make_append_only(regclass); DROP FUNCTION IF EXISTS nelsis_forbid_mutation() CASCADE;');
        // citext is left installed: other databases objects may depend on it and dropping it is not reversible-safe.
    }
};

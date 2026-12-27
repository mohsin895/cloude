<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Historical financial records are never deleted. Invoices, credit notes, the ledger and audit trails already
 * refuse deletes in the database; this adds the same protection to the records that explain them: payments,
 * refunds, orders, order items and subscriptions. A foreign-key cascade from a parent is blocked as well, so
 * removing a user, service or organisation can never silently erase money history.
 *
 * To correct a record, change its status (cancelled, voided, refunded) and keep the row.
 */
return new class extends Migration
{
    /** @var list<string> */
    private array $tables = ['payments', 'refunds', 'orders', 'order_items', 'subscriptions'];

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION nelsis_no_delete_financial() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'Rows in % are financial history and cannot be deleted. Change the status instead.', TG_TABLE_NAME
                    USING ERRCODE = 'restrict_violation';
            END;
            $$ LANGUAGE plpgsql;
        SQL);
        foreach ($this->tables as $t) {
            DB::unprepared("CREATE TRIGGER {$t}_no_delete BEFORE DELETE ON {$t} FOR EACH ROW EXECUTE FUNCTION nelsis_no_delete_financial()");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        foreach ($this->tables as $t) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$t}_no_delete ON {$t}");
        }
        DB::unprepared('DROP FUNCTION IF EXISTS nelsis_no_delete_financial()');
    }
};

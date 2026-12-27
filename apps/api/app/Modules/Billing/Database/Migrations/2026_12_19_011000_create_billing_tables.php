<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Billing module schema. Generated from tools/schema/spec.py for the initial release; from now on this
 * file is immutable once deployed. Change the schema with a new migration (docs/database/migrations.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        // BillingEntity
        Schema::create('billing_entities', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('name', 160);
            $table->string('legal_name', 200);
            $table->string('tax_number', 64)->nullable();
            $table->countryCode('country_code');
            $table->jsonb('address');
            $table->string('invoice_prefix', 12)->unique();
            $table->boolean('active')->default(true);
            $table->timestampsTz();
        });

        // InvoiceSequence
        Schema::create('invoice_sequences', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('billing_entity_id')->constrained('billing_entities')->restrictOnDelete();
            $table->smallInteger('year');
            $table->integer('last_number')->default(0);
            $table->unique(['billing_entity_id', 'year']);
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE invoice_sequences ADD CONSTRAINT invoice_sequences_check_1 CHECK (last_number >= 0)');

        // Invoice
        Schema::create('invoices', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('billing_entity_id')->constrained('billing_entities')->restrictOnDelete();
            $table->foreignUlid('organization_id')->constrained('organizations')->restrictOnDelete();
            $table->string('number', 40)->nullable()->unique();
            $table->enum('status', ['draft', 'unpaid', 'partially_paid', 'paid', 'overdue', 'void', 'refunded'])->default('draft');
            $table->currencyCode('currency');
            $table->decimal('fx_rate', 18, 8)->nullable();
            $table->money('subtotal');
            $table->money('tax_total')->default('0');
            $table->money('total');
            $table->money('amount_paid')->default('0');
            $table->foreignUlid('order_id')->nullable()->constrained('orders')->restrictOnDelete();
            $table->foreignUlid('subscription_id')->nullable()->constrained('subscriptions')->restrictOnDelete();
            $table->jsonb('billing_address')->nullable();
            $table->timestampTz('issued_at')->nullable();
            $table->timestampTz('due_at')->nullable();
            $table->timestampTz('paid_at')->nullable();
            $table->timestampTz('voided_at')->nullable();
            $table->string('pdf_path', 500)->nullable();
            $table->index(['organization_id', 'status']);
            $table->index(['status', 'due_at']);
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE invoices ADD CONSTRAINT invoices_subtotal_non_negative CHECK ("subtotal" >= 0)');
        DB::statement('ALTER TABLE invoices ADD CONSTRAINT invoices_tax_total_non_negative CHECK ("tax_total" >= 0)');
        DB::statement('ALTER TABLE invoices ADD CONSTRAINT invoices_total_non_negative CHECK ("total" >= 0)');
        DB::statement('ALTER TABLE invoices ADD CONSTRAINT invoices_amount_paid_non_negative CHECK ("amount_paid" >= 0)');
        DB::statement('ALTER TABLE invoices ADD CONSTRAINT invoices_check_1 CHECK (total = subtotal + tax_total)');
        DB::statement('ALTER TABLE invoices ADD CONSTRAINT invoices_check_2 CHECK (amount_paid <= total)');
        DB::statement('ALTER TABLE invoices ADD CONSTRAINT invoices_check_3 CHECK (status = \'draft\' OR number IS NOT NULL)');

        // InvoiceLine
        Schema::create('invoice_lines', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('invoice_id')->constrained('invoices')->cascadeOnDelete();
            $table->foreignUlid('service_id')->nullable()->constrained('services')->restrictOnDelete();
            $table->string('description', 300);
            $table->timestampTz('period_start')->nullable();
            $table->timestampTz('period_end')->nullable();
            $table->decimal('quantity', 12, 4)->default('1');
            $table->currencyCode('currency');
            $table->money('unit_amount');
            $table->decimal('tax_rate_percent', 7, 4)->default('0');
            $table->money('tax_amount')->default('0');
            $table->money('total');
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE invoice_lines ADD CONSTRAINT invoice_lines_unit_amount_non_negative CHECK ("unit_amount" >= 0)');
        DB::statement('ALTER TABLE invoice_lines ADD CONSTRAINT invoice_lines_tax_amount_non_negative CHECK ("tax_amount" >= 0)');
        DB::statement('ALTER TABLE invoice_lines ADD CONSTRAINT invoice_lines_total_non_negative CHECK ("total" >= 0)');
        DB::statement('ALTER TABLE invoice_lines ADD CONSTRAINT invoice_lines_check_1 CHECK (quantity > 0)');

        // CreditNote
        Schema::create('credit_notes', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('invoice_id')->constrained('invoices')->restrictOnDelete();
            $table->string('number', 40)->unique();
            $table->text('reason');
            $table->currencyCode('currency');
            $table->money('total');
            $table->timestampTz('issued_at');
            $table->foreignUlid('created_by')->constrained('staff_users')->restrictOnDelete();
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE credit_notes ADD CONSTRAINT credit_notes_total_non_negative CHECK ("total" >= 0)');

        // LedgerAccount
        Schema::create('ledger_accounts', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('code', 16)->unique();
            $table->string('name', 120);
            $table->enum('type', ['asset', 'liability', 'equity', 'revenue', 'expense']);
            $table->currencyCode('currency')->nullable();
            $table->boolean('is_system')->default(false);
            $table->timestampsTz();
        });

        // LedgerTransaction · append-only (UPDATE/DELETE blocked by trigger)
        Schema::create('ledger_transactions', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('type', 48);
            $table->nullableUlidMorphs('reference');
            $table->foreignUlid('organization_id')->nullable()->constrained('organizations')->restrictOnDelete();
            $table->currencyCode('currency');
            $table->string('description', 300);
            $table->timestampTz('occurred_at');
            $table->string('idempotency_key', 120)->unique();
            $table->nullableUlidMorphs('created_by');
            $table->timestampsTz();
        });
        DB::statement('SELECT nelsis_make_append_only(\'ledger_transactions\')');

        // LedgerEntry · append-only (UPDATE/DELETE blocked by trigger)
        Schema::create('ledger_entries', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('ledger_transaction_id')->constrained('ledger_transactions')->restrictOnDelete();
            $table->foreignUlid('ledger_account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->foreignUlid('organization_id')->nullable()->constrained('organizations')->restrictOnDelete();
            $table->foreignUlid('wallet_id')->nullable()->constrained('wallets')->restrictOnDelete();
            $table->currencyCode('currency');
            $table->money('debit')->default('0');
            $table->money('credit')->default('0');
            $table->index(['ledger_account_id', 'currency']);
            $table->index(['organization_id']);
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE ledger_entries ADD CONSTRAINT ledger_entries_debit_non_negative CHECK ("debit" >= 0)');
        DB::statement('ALTER TABLE ledger_entries ADD CONSTRAINT ledger_entries_credit_non_negative CHECK ("credit" >= 0)');
        DB::statement('ALTER TABLE ledger_entries ADD CONSTRAINT ledger_entries_check_1 CHECK ((debit = 0) <> (credit = 0))');
        DB::statement('SELECT nelsis_make_append_only(\'ledger_entries\')');

        // Double-entry invariant, checked at COMMIT: for every transaction and currency, debits = credits.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION nelsis_ledger_balanced() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE unbalanced record;
            BEGIN
                SELECT ledger_transaction_id, currency, SUM(debit) AS d, SUM(credit) AS c INTO unbalanced
                FROM ledger_entries WHERE ledger_transaction_id = NEW.ledger_transaction_id
                GROUP BY ledger_transaction_id, currency HAVING SUM(debit) <> SUM(credit) LIMIT 1;
                IF FOUND THEN
                    RAISE EXCEPTION 'Ledger transaction % is unbalanced in %: debit % credit %',
                        unbalanced.ledger_transaction_id, unbalanced.currency, unbalanced.d, unbalanced.c
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NULL;
            END $$;
            CREATE CONSTRAINT TRIGGER ledger_entries_balanced
                AFTER INSERT ON ledger_entries DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW EXECUTE FUNCTION nelsis_ledger_balanced();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS ledger_entries_balanced ON ledger_entries; DROP FUNCTION IF EXISTS nelsis_ledger_balanced() CASCADE;');
        Schema::dropIfExists('ledger_entries');
        Schema::dropIfExists('ledger_transactions');
        Schema::dropIfExists('ledger_accounts');
        Schema::dropIfExists('credit_notes');
        Schema::dropIfExists('invoice_lines');
        Schema::dropIfExists('invoices');
        Schema::dropIfExists('invoice_sequences');
        Schema::dropIfExists('billing_entities');
    }
};

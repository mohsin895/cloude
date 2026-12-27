<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Phase 08: billing, subscriptions and the financial engine.
 *
 *  - Issued invoices are immutable: amounts, customer details and lines can only change while the
 *    invoice is a draft. Corrections are credit notes (and reversing ledger entries), never edits.
 *  - Duplicate prevention: every generated invoice carries an idempotency key (unique), usage records
 *    and reminders are unique per natural key, scheduled runs are recorded per period.
 *  - Ledger reversals link to the transaction they correct (at most one reversal each).
 */
return new class extends Migration
{
    public function up(): void
    {
        // ---- Invoices -----------------------------------------------------------------------------
        Schema::table('invoices', function (Blueprint $table) {
            $table->enum('kind', ['one_time', 'recurring', 'renewal', 'usage', 'order', 'deposit', 'proration'])->default('one_time');
            $table->string('idempotency_key', 191)->nullable()->unique();
            $table->money('amount_credited')->default('0');
            $table->jsonb('customer')->nullable();
            $table->text('notes')->nullable();
            $table->timestampTz('period_start')->nullable();
            $table->timestampTz('period_end')->nullable();
            $table->timestampTz('sent_at')->nullable();
            $table->string('reporting_currency', 3)->nullable();
            $table->foreignUlid('recurring_template_id')->nullable();
            $table->foreignUlid('created_by')->nullable()->constrained('staff_users')->nullOnDelete();
            $table->index(['organization_id', 'issued_at']);
        });
        DB::statement('UPDATE invoices SET kind = \'order\' WHERE order_id IS NOT NULL');
        DB::statement('ALTER TABLE invoices ADD CONSTRAINT invoices_amount_credited_non_negative CHECK ("amount_credited" >= 0)');
        DB::statement('ALTER TABLE invoices DROP CONSTRAINT invoices_check_2');
        DB::statement('ALTER TABLE invoices ADD CONSTRAINT invoices_settled_not_over_total CHECK (amount_paid + amount_credited <= total)');
        DB::statement("ALTER TABLE invoices ADD CONSTRAINT invoices_issued_has_date CHECK (status = 'draft' OR issued_at IS NOT NULL)");

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION nelsis_invoice_immutable() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    IF OLD.status <> 'draft' THEN RAISE EXCEPTION 'Issued invoice % cannot be deleted; void it or issue a credit note', OLD.number USING ERRCODE = 'check_violation'; END IF;
                    RETURN OLD;
                END IF;
                IF OLD.status <> 'draft' AND (
                    NEW.number IS DISTINCT FROM OLD.number OR NEW.organization_id IS DISTINCT FROM OLD.organization_id OR NEW.billing_entity_id IS DISTINCT FROM OLD.billing_entity_id
                    OR NEW.currency IS DISTINCT FROM OLD.currency OR NEW.subtotal IS DISTINCT FROM OLD.subtotal OR NEW.tax_total IS DISTINCT FROM OLD.tax_total
                    OR NEW.total IS DISTINCT FROM OLD.total OR NEW.issued_at IS DISTINCT FROM OLD.issued_at OR NEW.billing_address IS DISTINCT FROM OLD.billing_address
                    OR NEW.customer IS DISTINCT FROM OLD.customer OR NEW.fx_rate IS DISTINCT FROM OLD.fx_rate OR NEW.kind IS DISTINCT FROM OLD.kind
                    OR NEW.period_start IS DISTINCT FROM OLD.period_start OR NEW.period_end IS DISTINCT FROM OLD.period_end
                    OR (NEW.status = 'draft')
                ) THEN
                    RAISE EXCEPTION 'Issued invoice % is immutable; corrections are credit notes', OLD.number USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER invoices_immutable BEFORE UPDATE OR DELETE ON invoices FOR EACH ROW EXECUTE FUNCTION nelsis_invoice_immutable();

            CREATE OR REPLACE FUNCTION nelsis_invoice_lines_immutable() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE parent_status text;
            BEGIN
                SELECT status INTO parent_status FROM invoices WHERE id = COALESCE(NEW.invoice_id, OLD.invoice_id);
                IF parent_status IS DISTINCT FROM 'draft' THEN
                    RAISE EXCEPTION 'Lines of an issued invoice cannot change' USING ERRCODE = 'check_violation';
                END IF;
                IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER invoice_lines_immutable BEFORE INSERT OR UPDATE OR DELETE ON invoice_lines FOR EACH ROW EXECUTE FUNCTION nelsis_invoice_lines_immutable();
        SQL);

        Schema::table('invoice_lines', function (Blueprint $table) {
            $table->enum('kind', ['plan', 'addon', 'setup', 'usage', 'domain', 'proration', 'deposit', 'fee', 'service', 'adjustment'])->default('service');
            $table->foreignUlid('subscription_id')->nullable()->constrained('subscriptions')->nullOnDelete();
            $table->string('tax_name', 120)->nullable();
            $table->boolean('tax_inclusive')->default(false);
            $table->string('revenue_account', 8)->nullable();
        });

        // Numbering for credit notes shares the per-entity, per-year sequence table.
        Schema::table('invoice_sequences', function (Blueprint $table) {
            $table->enum('kind', ['invoice', 'credit_note'])->default('invoice');
        });
        DB::statement('ALTER TABLE invoice_sequences DROP CONSTRAINT invoice_sequences_billing_entity_id_year_unique');
        DB::statement('ALTER TABLE invoice_sequences ADD CONSTRAINT invoice_sequences_entity_year_kind_unique UNIQUE (billing_entity_id, year, kind)');

        // ---- Credit notes (corrections) -----------------------------------------------------------
        Schema::table('credit_notes', function (Blueprint $table) {
            $table->foreignUlid('organization_id')->nullable()->constrained('organizations')->restrictOnDelete();
            $table->enum('kind', ['adjustment', 'refund', 'cancellation'])->default('adjustment');
            $table->enum('applied_to', ['invoice_balance', 'wallet', 'refund'])->default('invoice_balance');
            $table->money('subtotal')->default('0');
            $table->money('tax_total')->default('0');
            $table->foreignUlid('refund_id')->nullable()->unique()->constrained('refunds')->restrictOnDelete();
            $table->string('idempotency_key', 191)->nullable()->unique();
        });
        DB::statement('ALTER TABLE credit_notes ALTER COLUMN created_by DROP NOT NULL');
        DB::statement('ALTER TABLE credit_notes ADD CONSTRAINT credit_notes_totals CHECK (total = subtotal + tax_total)');
        DB::statement('SELECT nelsis_make_append_only(\'credit_notes\')');

        // ---- Ledger corrections ------------------------------------------------------------------
        Schema::table('ledger_transactions', function (Blueprint $table) {
            $table->foreignUlid('reverses_transaction_id')->nullable()->unique()->constrained('ledger_transactions')->restrictOnDelete();
        });

        // ---- Subscriptions -----------------------------------------------------------------------
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->enum('billing_model', ['advance', 'hourly_arrears'])->default('advance');
            $table->timestampTz('past_due_at')->nullable();
            $table->timestampTz('suspended_at')->nullable();
            $table->timestampTz('grace_until')->nullable();
            $table->timestampTz('renewal_invoiced_for')->nullable();
            $table->foreignUlid('plan_id')->nullable()->constrained('plans')->nullOnDelete();
        });
        DB::statement("UPDATE subscriptions SET billing_model = 'hourly_arrears' WHERE cycle = 'hourly'");
        DB::statement('UPDATE subscriptions s SET plan_id = pp.plan_id FROM plan_prices pp WHERE pp.id = s.plan_price_id');

        Schema::create('subscription_schedules', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('subscription_id')->constrained('subscriptions')->cascadeOnDelete();
            $table->enum('action', ['change_plan', 'cancel']);
            $table->jsonb('payload')->nullable();
            $table->timestampTz('effective_at');
            $table->enum('status', ['pending', 'applied', 'cancelled', 'failed'])->default('pending');
            $table->timestampTz('applied_at')->nullable();
            $table->text('result')->nullable();
            $table->nullableUlidMorphs('requested_by');
            $table->index(['status', 'effective_at']);
            $table->timestampsTz();
        });
        DB::statement("CREATE UNIQUE INDEX subscription_schedules_one_pending ON subscription_schedules (subscription_id, action) WHERE status = 'pending'");

        // ---- Usage-based and hourly billing ------------------------------------------------------
        Schema::create('metered_prices', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('plan_id')->constrained('plans')->cascadeOnDelete();
            $table->string('metric', 48);
            $table->string('label', 120);
            $table->string('unit', 24);
            $table->currencyCode('currency');
            $table->money('unit_amount');
            $table->decimal('included_quantity', 18, 6)->default(0);
            $table->timestampTz('effective_from');
            $table->timestampTz('effective_to')->nullable();
            $table->timestampsTz();
            $table->index(['plan_id', 'metric', 'currency']);
        });
        DB::statement('ALTER TABLE metered_prices ADD CONSTRAINT metered_prices_amount CHECK (unit_amount >= 0 AND included_quantity >= 0)');
        DB::statement("ALTER TABLE metered_prices ADD CONSTRAINT metered_prices_metric CHECK (metric ~ '^[a-z][a-z0-9_]{1,47}$')");

        Schema::create('usage_records', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('subscription_id')->constrained('subscriptions')->restrictOnDelete();
            $table->foreignUlid('organization_id')->constrained('organizations')->restrictOnDelete();
            $table->string('metric', 48);
            $table->decimal('quantity', 18, 6);
            $table->timestampTz('period_start');
            $table->timestampTz('period_end');
            $table->enum('source', ['hourly_accrual', 'provider', 'staff', 'import']);
            $table->string('idempotency_key', 191)->unique();
            $table->foreignUlid('invoice_id')->nullable()->constrained('invoices')->restrictOnDelete();
            $table->timestampTz('recorded_at');
            $table->timestampsTz();
            $table->index(['subscription_id', 'invoice_id', 'period_start']);
        });
        DB::statement('ALTER TABLE usage_records ADD CONSTRAINT usage_records_quantity CHECK (quantity >= 0)');
        DB::statement('ALTER TABLE usage_records ADD CONSTRAINT usage_records_period CHECK (period_end > period_start)');
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION nelsis_usage_records_guard() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'Usage records are append-only' USING ERRCODE = 'check_violation'; END IF;
                IF NEW.quantity IS DISTINCT FROM OLD.quantity OR NEW.metric IS DISTINCT FROM OLD.metric OR NEW.period_start IS DISTINCT FROM OLD.period_start
                   OR NEW.period_end IS DISTINCT FROM OLD.period_end OR NEW.subscription_id IS DISTINCT FROM OLD.subscription_id
                   OR (OLD.invoice_id IS NOT NULL AND NEW.invoice_id IS DISTINCT FROM OLD.invoice_id) THEN
                    RAISE EXCEPTION 'Usage records are append-only (only billing them is allowed)' USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER usage_records_guard BEFORE UPDATE OR DELETE ON usage_records FOR EACH ROW EXECUTE FUNCTION nelsis_usage_records_guard();
        SQL);

        // ---- Recurring invoices for custom contracts ---------------------------------------------
        Schema::create('recurring_invoice_templates', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('organization_id')->constrained('organizations')->restrictOnDelete();
            $table->string('name', 160);
            $table->currencyCode('currency');
            $table->jsonb('lines');
            $table->enum('interval', ['monthly', 'quarterly', 'annual']);
            $table->smallInteger('anchor_day');
            $table->string('timezone', 64);
            $table->smallInteger('due_days')->default(14);
            $table->timestampTz('next_run_at');
            $table->timestampTz('ends_at')->nullable();
            $table->boolean('active')->default(true);
            $table->foreignUlid('created_by')->nullable()->constrained('staff_users')->nullOnDelete();
            $table->timestampsTz();
            $table->index(['active', 'next_run_at']);
        });
        DB::statement('ALTER TABLE recurring_invoice_templates ADD CONSTRAINT recurring_invoice_templates_anchor CHECK (anchor_day BETWEEN 1 AND 28)');
        Schema::table('invoices', function (Blueprint $table) {
            $table->foreign('recurring_template_id')->references('id')->on('recurring_invoice_templates')->nullOnDelete();
        });

        // ---- Late payment management -------------------------------------------------------------
        Schema::create('invoice_reminders', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('invoice_id')->constrained('invoices')->cascadeOnDelete();
            $table->string('kind', 32);
            $table->timestampTz('sent_at');
            $table->unique(['invoice_id', 'kind']);
            $table->timestampsTz();
        });

        // Every scheduled billing job records the period it handled; a second run for the same period
        // finds the row and does only what is still outstanding.
        Schema::create('billing_runs', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('job', 48);
            $table->string('period_key', 64);
            $table->enum('status', ['running', 'completed', 'failed'])->default('running');
            $table->integer('processed')->default(0);
            $table->integer('failures')->default(0);
            $table->text('error')->nullable();
            $table->timestampTz('started_at');
            $table->timestampTz('finished_at')->nullable();
            $table->unique(['job', 'period_key']);
            $table->timestampsTz();
        });

        Schema::table('organizations', function (Blueprint $table) {
            $table->boolean('auto_pay_from_wallet')->default(true);
            $table->string('billing_email', 191)->nullable();
        });

        Schema::table('exchange_rates', function (Blueprint $table) {
            $table->foreignUlid('entered_by')->nullable()->constrained('staff_users')->nullOnDelete();
            $table->text('note')->nullable();
        });

        // One live payment attempt per invoice that is not part of an order (orders have their own index).
        DB::statement("CREATE UNIQUE INDEX payments_one_open_invoice_attempt ON payments (invoice_id) WHERE status IN ('initiated','pending') AND order_id IS NULL AND invoice_id IS NOT NULL");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS payments_one_open_invoice_attempt');
        Schema::table('exchange_rates', function (Blueprint $table) {
            $table->dropConstrainedForeignId('entered_by');
            $table->dropColumn('note');
        });
        Schema::table('organizations', function (Blueprint $table) {
            $table->dropColumn(['auto_pay_from_wallet', 'billing_email']);
        });
        Schema::dropIfExists('billing_runs');
        Schema::dropIfExists('invoice_reminders');
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropForeign(['recurring_template_id']);
        });
        Schema::dropIfExists('recurring_invoice_templates');
        Schema::dropIfExists('usage_records');
        DB::statement('DROP FUNCTION IF EXISTS nelsis_usage_records_guard()');
        Schema::dropIfExists('metered_prices');
        Schema::dropIfExists('subscription_schedules');
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('plan_id');
            $table->dropColumn(['billing_model', 'past_due_at', 'suspended_at', 'grace_until', 'renewal_invoiced_for']);
        });
        Schema::table('ledger_transactions', function (Blueprint $table) {
            // Append-only table: the column drop is DDL, allowed.
            $table->dropConstrainedForeignId('reverses_transaction_id');
        });
        DB::statement('DROP TRIGGER IF EXISTS credit_notes_append_only_row ON credit_notes');
        DB::statement('DROP TRIGGER IF EXISTS credit_notes_append_only_truncate ON credit_notes');
        DB::statement('ALTER TABLE credit_notes DROP CONSTRAINT IF EXISTS credit_notes_totals');
        Schema::table('credit_notes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('organization_id');
            $table->dropConstrainedForeignId('refund_id');
            $table->dropColumn(['kind', 'applied_to', 'subtotal', 'tax_total', 'idempotency_key']);
        });
        DB::statement('ALTER TABLE invoice_sequences DROP CONSTRAINT invoice_sequences_entity_year_kind_unique');
        DB::statement("DELETE FROM invoice_sequences WHERE kind <> 'invoice'");
        Schema::table('invoice_sequences', function (Blueprint $table) {
            $table->dropColumn('kind');
        });
        DB::statement('ALTER TABLE invoice_sequences ADD CONSTRAINT invoice_sequences_billing_entity_id_year_unique UNIQUE (billing_entity_id, year)');

        DB::statement('DROP TRIGGER IF EXISTS invoice_lines_immutable ON invoice_lines');
        DB::statement('DROP FUNCTION IF EXISTS nelsis_invoice_lines_immutable()');
        DB::statement('DROP TRIGGER IF EXISTS invoices_immutable ON invoices');
        DB::statement('DROP FUNCTION IF EXISTS nelsis_invoice_immutable()');
        Schema::table('invoice_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('subscription_id');
            $table->dropColumn(['kind', 'tax_name', 'tax_inclusive', 'revenue_account']);
        });
        DB::statement('ALTER TABLE invoices DROP CONSTRAINT IF EXISTS invoices_issued_has_date');
        DB::statement('ALTER TABLE invoices DROP CONSTRAINT IF EXISTS invoices_settled_not_over_total');
        DB::statement('ALTER TABLE invoices DROP CONSTRAINT IF EXISTS invoices_amount_credited_non_negative');
        DB::statement('ALTER TABLE invoices ADD CONSTRAINT invoices_check_2 CHECK (amount_paid <= total)');
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropIndex(['organization_id', 'issued_at']);
            $table->dropConstrainedForeignId('created_by');
            $table->dropColumn(['kind', 'idempotency_key', 'amount_credited', 'customer', 'notes', 'period_start', 'period_end', 'sent_at', 'reporting_currency', 'recurring_template_id']);
        });
    }
};

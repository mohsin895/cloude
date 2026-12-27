# Database migrations and rollback strategy

**Applies to:** `apps/api` (Laravel 12, PostgreSQL 16+). **Owner:** backend lead. **Status:** Phase 03.

## 1. Layout and ordering

| Location | Contents |
|---|---|
| `app/Core/Database/Migrations/` | Foundation: `citext` extension, append-only trigger functions, ISO currencies and countries, framework tables (cache, jobs, sessions, tokens, notifications), audit log, outbox, idempotency keys |
| `app/Modules/<Module>/Database/Migrations/` | One migration per module for the initial schema. Later changes are new files in the owning module |

Laravel collects migrations from every path and runs them in **global filename order**. Each file name starts with `2026_12_19_NNNNNN_`. The six-digit block puts the modules in dependency order:

```
000000 foundation   000100 reference   000200 framework   000300 platform
001000 Identity     002000 Companies   003000 Customers   004000 Providers
005000 Catalog      006000 Pricing     007000 Provisioning
008000 Domains      008100 Hosting     008200 Servers     008300 Gpu   008400 EmailServices
009000 Orders       010000 Wallets     010500 Subscriptions   011000 Billing (incl. ledger)
013000 Payments     014000 Support     015000 Cms         016000 Marketing
017000 Affiliates   018000 Analytics   019000 Ai          020000 Security   021000 Administration
```

A new migration uses the real current timestamp (`php artisan make:migration … --path=app/Modules/Billing/Database/Migrations`). Its timestamp sorts after every released file, so it always runs after the tables it depends on.

The initial module migrations came from `tools/schema/spec.py` through `tools/schema/generate.py`. That was a one-time scaffold. **Released migration files are never edited or regenerated.** A schema change is always a new migration.

## 2. Conventions enforced by the schema

* **Keys:** ULID primary keys (`char(26)`). Pure pivot tables (`permission_role`, `staff_role`, `provider_account_location`) use composite primary keys.
* **Referential integrity:** every relationship is a real foreign key.
  * `ON DELETE RESTRICT` protects financial and operational history: orders, invoices, payments, ledger, services and organisations.
  * `CASCADE` is used only for owned child rows, such as invoice lines, ticket messages and DNS records.
  * `SET NULL` is used for optional actors, such as an assigned staff member.
* **Money:** `DECIMAL(19,4)` via the `money()` Blueprint macro. Each money column sits next to a `char(3)` currency column with a foreign key to `currencies.code`.
  * Non-negative `CHECK` constraints apply unless the column is explicitly signed (for example, wallet balance).
  * There are no float or double columns anywhere. A test asserts this.
* **Time:** all timestamps are `timestamptz`.
  * The connection and `app.timezone` are UTC, and boot fails if `app.timezone` is not UTC.
  * Presentation uses `APP_DISPLAY_TIMEZONE`, the user's timezone or the `X-Timezone` header.
* **Business rules as `CHECK` constraints.** Examples:
  * `orders.total = subtotal − discount_total + tax_total`
  * a succeeded payment must have `verified_at`
  * a refund cannot be processing or succeeded without an approver
  * a published testimonial must have consent evidence
  * an executed AI tool call must be confirmed when it requires confirmation
* **Append-only tables:** `ledger_transactions`, `ledger_entries`, `audit_logs`, `order_status_history`, `subscription_events`, `security_events`, `login_attempts`, `referral_clicks` and `attribution_touches`.
  * A trigger (`nelsis_make_append_only`) rejects `UPDATE`, `DELETE` and `TRUNCATE`. Models also refuse updates and deletes.
  * Corrections are new, reversing rows.
* **Double entry:** the deferred constraint trigger `ledger_entries_balanced` rejects, at `COMMIT`, any ledger transaction whose debits and credits differ in any currency. `LedgerPoster` checks the same rule in PHP first.
* **Gapless invoice numbers:** `invoice_sequences` is updated under a row lock inside the issuing transaction, so a rollback also returns the number.
* **Partitioning:** `usage_samples` is range-partitioned by month. `analytics:partitions` creates partitions ahead of time, and a DEFAULT partition catches stray rows.

## 3. Rollback strategy

### 3.1 Every migration is reversible

Each `up()` has a matching `down()` that removes exactly what `up()` created: tables, triggers and functions. The `Migrations` test suite (`tests/Migrations/MigrationRollbackTest.php`) does the following on real PostgreSQL:

1. Migrates from empty.
2. Runs `migrate:reset` and asserts that no table or `nelsis_*` function is left.
3. Migrates again and asserts the same table count.
4. Rolls back one step and re-applies it.

CI fails if any migration cannot be reversed.

`citext` is the only object deliberately left behind on rollback. Extensions are shared at the database level, and dropping one in use is not safe.

### 3.2 Production changes use expand → migrate → contract

`down()` is a development tool. In production, a destructive down migration on a live database (one that drops a column holding data) is **not** the rollback plan. Changes are made so that the previous release keeps working against the new schema.

1. **Expand:** a release that only adds things: new nullable columns, new tables and new indexes (`CREATE INDEX CONCURRENTLY` in a migration with `$withinTransaction = false`). The old code ignores them.
2. **Migrate:** write to both old and new columns, then backfill in batches through a queued job, not inside the migration.
3. **Switch reads** to the new structure in the following release.
4. **Contract:** drop the old column or table only after one more release without problems.

Rolling back the application at any step means deploying the previous image. The schema is compatible with it by construction.

### 3.3 Rules for a migration in review

* It runs in a transaction. PostgreSQL DDL is transactional, so a failed migration leaves nothing behind.
* It takes no long locks:
  * no `ALTER TABLE … SET NOT NULL` on a large table without a prior `CHECK … NOT VALID` plus `VALIDATE CONSTRAINT`
  * no column type change that rewrites a large table
  * set `lock_timeout` for risky statements
* It never edits rows of append-only tables, and never changes a money column's scale or type in place.
* It contains no data backfills on large tables. Use a queued, resumable job instead.
* It is tested with `migrate`, `migrate:rollback --step=1` and `migrate` locally, and the CI rollback suite passes.

### 3.4 Release procedure

```bash
# 1. Point-in-time backup marker (see docs/operations/backup.md) — pgBackRest takes WAL continuously;
#    also take an on-demand snapshot before high-risk releases:
pgbackrest --stanza=nelsis backup --type=incr
# 2. Review the plan
php artisan migrate --pretend --force
# 3. Apply (single runner — the deploy job, never every app container)
php artisan migrate --force --isolated
# 4. If the release must be rolled back: redeploy the previous image (schema is backward compatible).
#    Only if a migration itself is faulty AND it is additive: php artisan migrate:rollback --step=1 --force
#    If data was damaged: restore to the marker using PITR (backup.md §4) — never hand-edit ledgers.
```

## 4. Seeder strategy

| Seeder | Environments | Idempotent | Contents |
|---|---|---|---|
| `ReferenceDataSeeder` | all | yes (upsert) | ISO 4217 currencies (subset) and ISO 3166 countries. `enabled` follows `ENABLED_CURRENCIES` |
| `AccessControlSeeder` | all | yes | Code-defined permissions, five staff roles, four organisation roles |
| `LedgerAccountsSeeder` | all | yes | System chart of accounts |
| `SupportDepartmentsSeeder` | all | yes | Sales, support, billing and abuse departments |
| `ProvidersSeeder` | all | yes | The `manual` provider (staff-provisioned services) |
| `DemoContentSeeder` | local and testing only (refuses elsewhere) | yes | Phase 02 demo catalog, locations, TLD prices and starter CMS content. Sets `settings.system.demo_data` so responses carry `meta.demo = true` |

Run `php artisan db:seed --force` on every deploy. It never overwrites staff-maintained fields such as `countries.sanctioned`.

Nothing that only Nelsis Limited can supply is seeded: real prices, the legal billing entity and tax registration, SLA targets, gateway or provider credentials, and staff accounts. Create the first administrator with:

```bash
php artisan nelsis:staff:create admin@your-domain --name="…" --role=super-admin   # prompts for the password
```

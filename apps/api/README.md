# NELSIS CLOUD API (Phases 03–04: backend foundation, identity and access)

Laravel 12 · PHP 8.3 · PostgreSQL 16 · Redis 7 (Horizon queues) · Sanctum 4 · Pest 4.

## Quick start

```bash
docker compose -f ../../docker-compose.yml up -d postgres redis   # or use local PostgreSQL 16 + Redis 7
cp .env.example .env && composer install && php artisan key:generate
php artisan migrate --seed            # reference data + (APP_ENV=local) demo catalog/content
php artisan serve                     # http://localhost:8000/api/v1/health
php artisan horizon                   # queues: payments, provisioning, webhooks, notifications, default, reports
php artisan schedule:work             # outbox relay, partitions, pruning
php artisan nelsis:staff:create you@example.com --name="You"   # first admin (prompts for a password)
```

Point the website at it with `NELSIS_API_URL=http://localhost:8000` and `NELSIS_API_SITE_KEY=<NELSIS_SITE_KEY>`.

API docs (local only): `http://localhost:8000/docs/api`. Exported OpenAPI: `../../docs/api/backend.openapi.json`. The hand-written website contract is `../../docs/api/public-api.openapi.yaml`.

## Tests and quality

```bash
createdb nelsis_test                           # PostgreSQL, owned by the DB_USERNAME role
composer test        # Pest (240 tests): Unit, Migrations (full rollback check), Feature, all on real PostgreSQL
composer analyse     # Larastan level 5
composer lint        # Pint
```

## Structure

```
app/Core/                    cross-cutting infrastructure
  Http/ApiResponse.php       {data, meta} success envelope
  Exceptions/ProblemRenderer RFC 9457 problem+json for every error (stable `code`, request_id)
  Http/Middleware/           request id, JSON, timezone, site key, idempotency, security headers
  Database/                  base models (ULID, timestamptz, display-timezone serialisation),
                             Blueprint macros money()/currencyCode()/countryCode(), morph map,
                             foundation migrations (extensions, append-only triggers, ISO tables,
                             framework tables, audit_logs, outbox_events, idempotency_keys)
  Support/Money/             MoneyMath + MoneyCast (brick/money; floats rejected)
  Support/Time/              TimePresenter (UTC storage → display timezone)
  Audit/                     Auditable trait + AuditLogger (append-only, secrets redacted)
  Outbox/                    transactional outbox (outbox:relay)
  Website/                   RevalidateWebsite job (Next.js on-demand ISR)
app/Modules/<Name>/          25 business domains (config/modules.php)
  Database/Migrations/       loaded automatically, run in global filename order
  Models/                    Eloquent models with relationships
  Routes/api_v1.php          mounted under /api/v1
  <Name>ServiceProvider.php  optional, auto-registered
```

Modules: Identity, Customers, Companies, Catalog, Pricing, Orders, Billing (invoices + double-entry ledger), Payments, Subscriptions, Wallets, Domains, Hosting, Servers, GPU, Email Services, Providers, Provisioning, Support, AI, Marketing, CMS, Affiliates, Analytics, Security, Administration. 126 tables, 107 models.

## Working endpoints

| Area | Endpoints |
|---|---|
| Health | `GET /up` (liveness), `GET /api/v1/health` (DB and Redis readiness) |
| Public website API | All 15 endpoints of `public-api.openapi.yaml`, backed by the database |
| Customer identity (Phase 04) | `auth/*`: register, login, the MFA step, logout, profile, email verification, password forgot/reset/change, MFA setup/confirm/disable/recovery codes, sessions, devices, login history, security events, notifications, optional social sign-in (Google, GitHub) with linking, SSO discovery |
| Organisations (Phase 04) | `organizations/*`: create and list, details, members (role change and removal), leave, ownership transfer, invitations (send, resend, withdraw, preview, accept), organisation-scoped API tokens |
| Customer portal (Phase 05) | `organizations/{organization}/…`: `dashboard`; `services` (list, detail, `usage`, power `actions`, `cancellation`); `domains`; `dns/zones` and record CRUD; `email/domains` and mailboxes; `billing/summary`, `spending`, `invoices`, `payments`, `wallet`, `subscriptions`; `support/departments` and `tickets` (create, reply, close). Lists filter, search, sort, paginate and export CSV (`?format=csv`) |
| Cart, checkout and orders (Phase 07) | Cart: `cart`, `cart/items`, `cart/claim`. Organisation: `organizations/{organization}/checkout`, `…/orders`, `…/orders/{order}/payments` (Idempotency-Key), `…/payments/{payment}/check`, `…/bank-transfer`, `…/cancel`. Providers: `payments/notifications/{gateway}`. Development: `payments/sandbox/{token}`. Staff: `staff/orders/*`, `staff/payment-gateways` |
| Hosting control panels (Phase 09) | Portal: `organizations/{organization}/hosting`, `hosting/{account}` (+ `/operations`, `/refresh`, `/databases`, `/ftp`, `/dns`, `/dns/delete`, `/ssl`, `/ssl/auto`, `/backups`, `/password`, `/sso`, `/sub-accounts`); changes need an Idempotency-Key and return 202 with the queued operation. Staff: `staff/hosting/*` (servers, test, status, webhook secret, packages, accounts and actions, link, migrate, migrations, operations, retry, cancel, webhook events). Webhooks: `POST hosting/webhooks/{server}` (HMAC-signed). Scheduler: `nelsis:hosting:dispatch` every minute, `nelsis:hosting:sync` hourly |
| Billing and finance (Phase 08) | Portal: `organizations/{organization}/billing/invoices/{id}/pdf`, `…/pay` (Idempotency-Key), `…/payments/{p}/check`, `…/bank-transfer`, `…/resend`, `credit-notes/{id}/pdf`, `wallet/deposits` (Idempotency-Key), `subscriptions/{id}`, `…/change-preview`, `…/change` (Idempotency-Key), `…/schedules/{s}`, `settings`. Staff: `staff/billing/*` (invoices, credit notes, voids, extensions, transfers, refunds, subscriptions, wallets and credits, usage, metered prices, recurring templates, policy, exchange rates, currencies, analytics, reconciliation, exports, runs). Scheduler: `nelsis:billing:run` hourly |
| Catalog and pricing (Phase 06) | Public: `products/{slug}`, `catalog/search`, `catalog/compare`, `catalog/recommend`, `pricing/quote`, `quote-requests`. Staff: `staff/catalog/*` (products, plans, attributes, prices, options, add-ons, cycles, regions, tax rules, promotions, contract prices, capacity, quote requests). Portal: `organizations/{organization}/quotes` |
| Staff identity and admin (Phase 04) | `staff/auth/*` (sign-in with mandatory MFA and an enrolment token, sessions, password); `staff/users`, `staff/roles`, `staff/permissions` (RBAC); `staff/activity` (activity log); `staff/security/*` (IP blocks, events); `staff/customers/{id}/sessions`, `staff/customers/{id}/unlock` |

340 routes under `/api/v1`. Billing design: `../../docs/billing/financial-engine.md`. Hosting panels: `../../docs/hosting/control-panels.md`. Identity design: `../../docs/security/identity-and-access.md`. Portal design: `../../docs/portal/customer-portal.md`.

Local demo data for the portal (refuses outside `local`/`testing`): `php artisan nelsis:demo-customer you@example.com` creates a customer with a labelled demo organisation (services of every type, usage history, domains, DNS, email, 12 months of invoices and payments, a wallet and tickets).

## Rules the code enforces

* Money is `DECIMAL(19,4)` plus an ISO currency foreign key. Arithmetic uses brick/money. The API returns integer `amount_minor`. Floats are rejected on write, and a test asserts that no float columns exist.
* Timestamps are stored as UTC `timestamptz`. Responses use ISO 8601 with an offset in the display timezone. `meta.generated_at` is UTC.
* Ledger entries, audit logs and security logs are append-only (database triggers). A transaction whose debits and credits differ is rejected at commit.
* Issued invoices, their lines, credit notes and usage records cannot be changed or deleted (database triggers). Corrections are credit notes or reversing entries. Invoices raised by jobs carry unique idempotency keys, so a repeated billing run cannot create a duplicate.
* Domain availability and transfer eligibility are reported as unknown until a real registrar adapter exists (`REGISTRAR_DRIVER=null`).
* Testimonials can be published only with recorded consent evidence (CHECK constraint).
* A payment cannot be `succeeded` without `verified_at`. A refund cannot be processed without an approver. An AI tool call needing confirmation cannot be `executed` unconfirmed.
* Secrets are encrypted at rest (`encrypted` casts) and redacted from audit logs. No default admin exists, and no credential is seeded.
* Passwords are hashed with Argon2id. Accounts lock after repeated failures, IPs that spray passwords are blocked automatically, MFA challenges are single-use and limited, and recovery codes are keyed hashes.
* Sessions are bearer tokens held by the Next.js server in httpOnly cookies (BFF). Laravel has no cookie or session authentication at all.

See `../../docs/database/migrations.md` (schema conventions, rollback strategy, seeders) and `../../docs/operations/backup.md` (backup and restore plan).

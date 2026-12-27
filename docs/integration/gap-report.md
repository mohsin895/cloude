# Integration gap report (Step 1: audit before any change)

Date: 24 Dec 2026. Method: automated, read-only inspection of the repository at the end of Phase 19: route table (740 API routes), a freshly migrated PostgreSQL 16 database (231 tables), static matching of the web app's API calls to routes, permission cross-check, and the Phase 19 test results (663 backend, 62 browser tests passing). Heuristics are named as such. Nothing was modified while auditing.

## What was checked and found sound

| Area | Result |
|---|---|
| Frontend → backend endpoints | 235 distinct API paths in the web app; 215 match a route directly. The other 20 are page URLs or helpers that build the path at run time (`/staff/{x}/{x}` style); their flows are covered by Playwright. **No definite missing endpoint.** |
| Unauthenticated mutating routes | 30 (webhooks, public forms, OAuth token, cart). **All 30 are rate-limited**; forms need the site key; webhooks need a URL secret or provider signature. |
| Permissions | 46 permissions required by routes, all defined. Web checks four organisation-role permissions (`members.manage`, `org.manage`, …) that live in `OrganizationAccess`, not staff roles: consistent. |
| Input validation | 4 controller methods read raw input; all four whitelist or validate by hand. |
| Schema | 231 tables, every table has a primary key, 396 foreign keys all validated, 198 unique and 300 check constraints. 176 foreign-key indexes (Phase 18). |
| Money safety | Unique keys on payment gateway transaction (gateway + txn id), payment reference, idempotency keys on orders, payments, refunds, invoices, ledger; one open payment attempt per order and per invoice; gapless invoice numbers. Append-only triggers on ledger, audit, credit notes, order history, events, operation logs; immutability trigger on issued invoices and lines. |
| Service ownership | One `services` table is the parent of subscriptions, domains, hosting accounts, servers, mail domains, order items, provisioning jobs, tickets, usage. |
| Queues | Every `onQueue()` name (notifications, provisioning, webhooks, payments) has a Horizon supervisor; `default` and `reports` are covered. |
| Mock interfaces | `apps/mock-api` is a developer-only script; nothing in the web app references it, and neither production Dockerfile copies it. The "Development preview" banner appears only when the API says the data is demo data. |
| Dead code | Every `components/` and `lib/` module in the web app is imported somewhere. 10 of 56 design-system exports are unused by the web app (icons, helper hooks): harmless. Older module folders (Servers, Gpu, Wallets, Analytics, Affiliates, Subscriptions) hold models and migrations that are used by the later modules, not duplicates. |

## Gaps found

Severity: **High** = could cause data loss, a security hole, or a wrong charge. **Medium** = weakens a required property. **Low** = quality.

| ID | Sev | Finding | Plan |
|---|---|---|---|
| G1 | High | **Production boot guard is incomplete.** The API refuses to start in production only with the payment sandbox or debug on. It still starts with development values: the example `WEBSITE_REVALIDATE_SECRET=dev-secret`, database password `nelsis`, empty site key or origin secret, `http://` application URL, non-secure session cookies, log/array mailer. Required by the brief: "Never place development credentials in production." | Add a production configuration guard and a `nelsis:preflight` command; run it in `deploy.sh` before switching containers. Tests. |
| G2 | High | **No database-level delete protection on financial parents.** Payments, refunds, orders, order items and subscriptions can be deleted by any code path or direct SQL, and foreign keys cascade from orders to their items, history and events. Invoices, credit notes, the ledger and audit trails are already protected. Brief: "Do not delete historical financial records." | Migration adding delete guards to `payments`, `refunds`, `orders`, `order_items`, `subscriptions`, `wallets`, `payment_allocations`. Tests. |
| G3 | Medium | **A customer lifecycle is traceable only by reading eight tables.** Stages are recorded (order events, payments, invoices, ledger, provisioning, subscription events, notifications, audit), but nothing assembles them, and no test follows one purchase through all stages. Brief: "Every stage must be traceable." | Staff endpoint `GET /staff/orders/{order}/trace` returning one ordered timeline with a completeness checklist; a lifecycle test from order to cancellation asserting every stage appears and amounts reconcile. |
| G4 | Medium | **Reconciliation across payments, invoices, ledger and wallet is checked in pieces.** Per-table tests exist; no single check proves for a period that gateway-confirmed payments = allocated invoice payments = ledger cash entries, per currency. | Add a reconciliation invariant command/test using the existing ledger, and run it in the lifecycle test. |
| G5 | Low | Two columns look like missing foreign keys: `integration_alerts.webhook_endpoint_id`, `oauth_refresh_tokens.access_token_id`. The other 50 unlinked `*_id` columns are deliberate: polymorphic actors (`actor_id` with a type), external provider identifiers, framework tables. | Add the two keys if column types allow; document the rest. |
| G6 | Low | 12 API routes have no frontend use: AI server anomalies and forecast, AI classify, AI conversation detail (customer and staff), customer support chat list and detail, security-event lists, SSO discovery, catalog quote preview. | Document as backend-only (PARTIAL UI). No removal: the brief says not to drop useful features. |
| G7 | Medium (architecture) | **Four stores of provider credentials**: payment gateways, hosting servers, compute provider accounts/secrets, and the Phase 17 integration connections. All are encrypted and never returned by the API. The Phase 17 center is the directory and health view, not yet the single source. | Not merged here (a merge would touch every provider adapter and re-key stored secrets, a high-risk change without live providers to test against). Recorded as a limitation with a migration path. |
| G8 | Medium (verification) | **No `composer.lock`; PHP dependencies unaudited** (Packagist unreachable here). | BLOCKED: needs a connected machine. |
| G9 | Medium (verification) | **No live provider test is possible here**: payment gateways, registrar, hosting panels, Proxmox/Hetzner/SolusVM/Virtualizor, Mailcow, AI, Google/Meta. All adapters are verified against fakes written from published contracts only. | BLOCKED: needs credentials and approval. Documented per provider. |
| G10 | Low (performance) | Public catalog reads are the slowest hot path in the load test (search about 31 requests/s, median 1.1 s at 32 concurrent connections on a 2-core sandbox with PHP's built-in server and no OPcache). Not a capacity statement. | Measure on real hardware; no code change justified by sandbox numbers. |
| G11 | Low | Parallel "operation" tables (domain, hosting, compute, mail) and four usage-sample tables share a pattern but not a table. Deliberate: each provider family has different states. Merging would be a rewrite. | Documented in the architecture document. |

## Order of work

G1 → G2 → G3/G4 → G5, then the full regression, then deliverables with a PASS / PARTIAL / BLOCKED / FAIL classification per module.

## Resolution (end of this pass)

| ID | Outcome |
|---|---|
| G1 | **Fixed.** `ProductionGuard` + boot check (web requests refuse to serve in production with example secrets, default DB password, http URL, log mailer, insecure cookies, demo data, no app key) and `php artisan nelsis:preflight [--strict]`. 14 unit tests. Add `php artisan nelsis:preflight` to the deploy step. |
| G2 | **Fixed.** Migration `2027_02_02_000100_financial_delete_guards`: database refuses DELETE on payments, refunds, orders, order items, subscriptions, including cascades. Tested through the real purchase flow. Rollback tested. |
| G3 | **Fixed.** `GET /api/v1/staff/orders/{order}/trace` (permission `orders.view`) and `LifecycleTraceTest`: one purchase through order, payment, verification, invoice, ledger, provisioning, activation, subscription; cancellation on its own order; staff only. |
| G4 | **Fixed for an order.** The trace reconciles confirmed payments, invoice allocations and invoice paid amounts as exact decimals; the test also proves the ledger balances and that duplicate provider notifications leave counts unchanged. Period reconciliation remains the existing finance report. |
| G5 | **Half fixed.** FK + index added for `integration_alerts.webhook_endpoint_id`. `oauth_refresh_tokens.access_token_id` left unlinked on purpose: access-token rows are pruned independently of refresh tokens. |
| G6–G11 | Documented, unchanged: see `remaining-limitations.md`. |

Also found while writing the trace test: `bcmath` is not installed in this PHP, so money comparison must use `brick/math` (the trace does); the deploy image should keep to that rule.

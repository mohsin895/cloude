# System architecture (as built)

```
 Browser ──HTTPS──▶ Nginx ──▶ Next.js (apps/web)  ──server-side──▶ Laravel API (apps/api) ──▶ PostgreSQL
                      │         • public site, SEO                    • /api/v1 (740 routes)       • 231 tables
                      │         • customer portal, staff console      • modular monolith           • triggers guard money
                      └──────▶  same-origin BFF routes only           • Horizon workers ──▶ Redis  Redis: queues, cache,
                               (browser never holds provider keys)    • scheduler                  rate limits, locks
                                                                       │
                                  providers (always server-side, credentials encrypted):
                                  payment gateways · registrar · control panels · hypervisors · mail · AI
                                  ◀── signed webhooks / return URLs (verified before any state change)
```

## Rules the whole system follows

1. **The browser talks only to the web app's own origin.** Cookies and tokens are handled by the server side of Next.js; provider keys never reach frontend code.
2. **The API is the only writer of business state.** Every route has an actor guard (`customer`, `staff`, public site key, or a secret webhook), organisation membership, and a named permission for staff.
3. **Money is decimal, per currency.** Amounts are PostgreSQL `numeric` and PHP `brick/math`; each row carries a currency code. Issued invoices, credit notes, ledger entries and audit trails are append-only or immutable in the database; payments, refunds, orders, order items and subscriptions cannot be deleted.
4. **Nothing is activated on a redirect.** A payment counts only after a provider-confirmed answer (webhook or server-to-server lookup) whose amount and currency match; a fulfilment step then runs on a queue and is idempotent.
5. **A service exists once.** `services` is the parent of subscriptions, domains, hosting accounts, servers, mail domains, provisioning jobs, tickets and usage; every order item links to the service it created.
6. **Provider differences live in adapters.** Each family (payments, hosting, compute, domains, mail, AI) has one interface; the orchestration, retries, logging and permissions are shared.

## Modules (`apps/api/app/Modules`)

| Layer | Modules |
|---|---|
| Identity and control | Identity (customers, staff, MFA, RBAC, sessions), Security, Administration, Companies |
| Commerce | Catalog, Pricing, Orders, Payments, Billing (invoices, credit notes, ledger, usage, dunning, reports), Subscriptions, Wallets, Affiliates |
| Fulfilment | Provisioning, Hosting, Compute, Gpu, Servers, Domains, EmailServices, Providers |
| Customer | Portal, Support (tickets, chat, KB), Notifications, Status |
| Growth and ops | Marketing, Cms, Analytics, Management (KPI, approvals, quotations, resellers), Integrations (registry, developer platform), Ai |

Older folders `Servers`, `Gpu`, `Wallets`, `Analytics`, `Affiliates`, `Subscriptions`, `Customers`, `Providers` hold models and migrations that the newer modules use; they carry no parallel business logic.

## Request lifecycle of one purchase

Cart (prices from the database) → checkout creates the order, items and an invoice → payment attempt (one open attempt per order) → provider confirmation → payment, invoice allocation and ledger posting in one transaction → order `paid` → provisioning job on the `provisioning` queue → adapter call → service `active`, subscription created, notification sent → renewals by the scheduler (invoice once per period, dunning, suspension, reinstatement on payment) → cancellation (end of period) or termination. `GET /api/v1/staff/orders/{order}/trace` returns this chain from the rows each stage wrote, with a reconciliation of payments, allocations and invoice totals.

## Runtime

Docker Compose package in `deploy/`: nginx (TLS, security headers), web, api (php-fpm), horizon, scheduler, postgres with WAL archiving, redis, certbot; networks keep the database and Redis off the edge network. Monitoring stack (Prometheus, Alertmanager, Grafana, Loki) is a separate compose file. See `docs/deployment/`.

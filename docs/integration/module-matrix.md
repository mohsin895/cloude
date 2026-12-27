# Module classification

- **PASS**: implemented and tested; no external dependency left.
- **PARTIAL**: implemented with a stated limitation.
- **BLOCKED**: code and tests exist (against fakes), but live use needs provider credentials, external approval or infrastructure that this environment does not have.
- **FAIL**: not working. **None known.** "None known" is not proof there are none: the tests cover what they cover.

| Module / workflow | Status | Evidence | What is missing |
|---|---|---|---|
| Customer registration, login, lockout, sessions, password recovery | PASS | Identity Pest suite; customer-auth Playwright | — |
| MFA (customers; mandatory for staff in production) | PASS | MfaTest, StaffAuthTest; Playwright | — |
| Roles and permissions (customer A vs B, staff roles, support limits) | PASS | Admin/Identity/Security suites, org isolation tests; 46 route permissions all defined | — |
| Catalog, pricing, search, compare, recommend | PASS | Catalog suite; Playwright | — |
| Cart, checkout, order state machine | PASS | Orders suite; Playwright; lifecycle trace test | — |
| Payment core (verification before activation, replay/forgery, mismatch review, retry, bank transfer, balance) | PASS | PaymentVerificationTest, GatewayLifecycleTest, LifecycleTraceTest | — |
| Gateways SSLCommerz, aamarPay, shurjoPay, Stripe, PayPal | BLOCKED | Adapter tests against fakes | Merchant credentials; sandbox then live run; webhook URLs registered |
| Invoices, credit notes, ledger, tax, multi-currency | PASS | Billing suite; DB immutability triggers | — |
| Renewals, dunning, suspension, reinstatement | PASS | SubscriptionBillingTest (scheduler logic) | No browser flow for scheduler run |
| Refunds (four-eyes, idempotent) | PASS (internal) / BLOCKED (provider side) | FulfilmentAndAdminTest, GatewayLifecycleTest | Real gateway refund |
| Financial history protection | PASS | Delete guards on payments, refunds, orders, order items, subscriptions (new); append-only ledger/audit/events; immutable invoices | — |
| Order traceability and reconciliation | PASS | `GET /staff/orders/{id}/trace`, LifecycleTraceTest | Cross-period reconciliation report is the existing finance report |
| Hosting (cPanel, Plesk, DirectAdmin) | BLOCKED | Hosting suite, Playwright with fake panel | Real panel servers |
| VPS and dedicated (Proxmox, Hetzner Cloud/Robot, SolusVM 2, Virtualizor) | BLOCKED | Compute suite, Playwright with fake Proxmox | Real hypervisor/provider accounts |
| GPU allocation and hourly billing | PASS (logic) / BLOCKED (hardware) | Compute/GpuTest | Real GPU node; no browser ordering flow |
| Domains (DNSimple) | BLOCKED | Domains suite, Playwright incl. renewal | Registrar account; other registrars not built |
| Email (Mailcow, Postmark, SMTP) | BLOCKED | EmailServices suite, Playwright | Real mail servers/accounts |
| Support: tickets, SLA, attachments, chat, KB, status page | PASS | Support suite; Playwright | — |
| Notifications: in-app and email through the platform mailer | PASS | Notifications suite | Email delivery needs a real mail provider (see Email) |
| Notifications: SMS, WhatsApp, push | BLOCKED | Adapter tests | Provider accounts |
| AI assistant and staff tools (permission boundaries, approvals, redaction) | PASS (boundaries) / BLOCKED (live model) | Ai suite; Playwright | API key; model output quality unmeasured |
| Management ERP (KPIs, approvals, quotations, resellers, wallet credit, affiliates) | PASS | Management suite | — |
| Integration center and developer platform (keys, OAuth, webhooks, logs) | PASS | Integrations suite | Credential stores still four (see limitations) |
| Security controls (headers, rate limits, MFA, encryption, audit, production guard) | PASS | Security suite, ProductionGuardTest | — |
| Security assurance (pentest, WAF live, PHP dependency audit) | BLOCKED | npm audit 0, secret scan clean | Pentest; `composer.lock` + `composer audit`; edge rules applied |
| SEO (sitemap, canonicals, schema, redirects) | PARTIAL | SEO audit | 3 length warnings carried over |
| Advertising and tracking (consent, GTM, GA4, Meta) | PARTIAL | Consent test; fake conversions | Tags unverified live; Google Ads server-side upload not built |
| Web UI: design system, responsive, light/dark, states | PARTIAL | Playwright (62 tests), tsc, Vitest | Automated accessibility: colour-contrast and name-mismatch findings carried over; no manual screen-reader pass |
| Database (clean install, rollback, constraints, indexes) | PASS | Fresh migrate in 2 s; rollback and re-migrate; FK index test; 231 tables | — |
| Backup and restore | PARTIAL | DR drill on a sandbox copy | PITR from WAL never drilled; offsite target not set |
| Performance | PARTIAL | Load test at 32 connections | Production hardware, caches, scale |
| Deployment package (Docker, Nginx, compose, CI/CD, rollback) | BLOCKED | Compose config validated, scripts syntax-checked | Never built or run: no container engine here |
| Monitoring and alerting | BLOCKED | Config and dashboards parse | Never run |
| Incident response | PARTIAL | Written guide | Not rehearsed |

## Verdict

**Production readiness is not declared.** Every workflow that depends only on this application passes. The workflows a customer needs in order to pay, receive a server, a domain or a mailbox depend on providers and on infrastructure that were not available here, and the deployment package has never been built. The blocking items are listed with owners and steps in `remaining-limitations.md` and `docs/deployment/production-checklist.md`.

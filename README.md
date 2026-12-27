> **Launching this project? Start with [START-HERE.md](START-HERE.md).** The text below is the original Phase 01–04 notes; the documentation index is `docs/INDEX.md`.

# NELSIS CLOUD — Phases 01–04: Design system, public website, backend foundation, identity

Monorepo with the `@nelsis/ui` design system package and a Next.js app that uses it.

```
packages/ui/
  tokens/source.mjs           single source of truth for every token
  scripts/build-tokens.mjs    → src/styles/tokens.css, typography.css, src/tokens/tokens.generated.ts,
                                design-system/project/tokens.json (+ WCAG contrast audit, fails the build)
  scripts/build-docs-bundle.mjs → design-system/project/components/bundle.{js,css}, index.d.ts
  src/styles/                 tokens.css · theme.css (Tailwind v4 bridge) · typography.css · base.css · index.css
  src/components/             Button, Field/Input/Textarea/Select/Checkbox/Switch, Badge/StatusPill, Card,
                              DataTable, Tabs/Breadcrumbs/Sidebar/TopNav/Pagination, Modal/Drawer,
                              Alert/Toast/Tooltip, Spinner/Skeleton/Progress, StatCard/Sparkline/UsageMeter/
                              ResourceCard/EmptyState/Avatar, ThemeProvider/ThemeToggle
  src/motion/                 presets (Framer Motion), Reveal/Stagger/CountUp, useGsapTimeline,
                              three/CloudScene (React Three Fiber) + CloudSceneLazy
  src/icons/                  Icon registry (Lucide + 4 NELSIS glyphs)
  src/brand/Logo.tsx          logo integration (official mark slot + typographic lockup)
  src/lib/                    cn(), formatMoney() (BDT lakh grouping, hydration-safe)
  test/                       Vitest + Testing Library
  design-system/              documentation site source (README brand book, previews, cover)
apps/web/                     Next.js 16 App Router: / (cinematic landing demo), /design-system (live showcase)
```

## Run

Requires Node 20.9+ (tested on Node 22).

```bash
npm install
npm run tokens        # regenerate token outputs + contrast audit
npm run dev           # http://localhost:3000 and http://localhost:3000/design-system
npm run typecheck
npm test
npm run build         # production build of apps/web
npm run docs:bundle -w @nelsis/ui   # rebuild the documentation bundle
```

## Versions used

Next.js 16.5.3 · React 19.3.1 · Tailwind CSS 4.3.5 · motion (Framer Motion) 15.0.3 · GSAP 3.15.1 ·
@react-three/fiber 9.8.2 · three 0.187.0 · lucide-react 1.94.0 · TypeScript 5.9.3 · Vitest 5.1.2.

## Using it in an app

```css
/* app/globals.css */
@import "tailwindcss";
@import "@nelsis/ui/styles.css";
```

```tsx
// app/layout.tsx: inline themeInitScript in <head>, then
<ThemeProvider><MotionProvider><ToastProvider>{children}</ToastProvider></MotionProvider></ThemeProvider>
```

Entry points: `@nelsis/ui` (components, tokens, icons), `@nelsis/ui/motion` (Framer Motion + GSAP),
`@nelsis/ui/three` (3D scene, kept separate so three.js never loads by accident).

## Open items

- Official Nelsis Limited logo file: add SVG exports and pass them to `<Logo mark={{ light, dark }} />`.
- Components deferred to the phases that need them: combobox, dropdown menu, date picker, file upload, full charts.

---

# Phase 02: Public website

32 server-rendered pages in `apps/web/app/(site)`. **All packages, prices, locations, FAQs, blog, knowledge
base and legal text come from the Laravel public API** (`docs/api/public-api.openapi.yaml`). No prices are
hard-coded; if the API is unreachable, pages render a "temporarily unavailable" state instead of invented numbers.

| Route | Pages |
| --- | --- |
| `/` | Home: hero + interactive globe, API service categories, domain search, infrastructure diagram, server comparison, reliability, map, security, AI, CMS testimonials, pricing highlights, FAQ, CTA |
| `/[slug]` | 15 product pages from one template: cloud, shared, WordPress, reseller, business hosting; VPS, VDS, dedicated, GPU, custom servers; business email, SSL, CDN, backup, managed cloud |
| `/domains`, `/domains/transfer` | Live availability search, TLD prices, transfer eligibility checker |
| `/pricing`, `/compare` | Every category from the API; spec table built from whatever specs the API returns |
| `/data-centers`, `/enterprise`, `/about`, `/contact` | Locations map, enterprise form, company page, contact form (server action) |
| `/blog`, `/blog/[slug]`, `/knowledge-base`, `/knowledge-base/[slug]`, `/faq` | CMS content (Markdown, rendered without raw HTML) |
| `/legal/[slug]` | Terms, Privacy, Refund, Acceptable Use, SLA from the CMS; drafts are labelled and `noindex` |

## Running it

```bash
cp apps/web/.env.example apps/web/.env.local   # NELSIS_API_URL=http://localhost:8787
npm run dev:api                                # development-only demo API (all responses flagged demo)
npm run dev                                    # http://localhost:3000
```

The demo API (`apps/mock-api`) implements the contract with labelled demo data so the site can be reviewed
before Laravel exists; the site shows a "Development preview" banner while it is in use. It deliberately
returns **no testimonials** and **no SLA uptime figure**: those sections stay hidden until real, approved
content exists in the CMS. Never point production at it.

## How data flows

- `lib/api/client.ts` (server-only): fetches with ISR (5 min catalog/CMS, 60 min site/locations/legal),
  cache tags per resource, 6 s timeout, never throws into pages.
- Prices come back in every currency; the BDT/USD switch is client-side, so pages stay static.
- Browser-facing actions go through Next route handlers (`/api/domains/check`, `/api/domains/transfer`) and a
  server action (contact/quote), with validation, per-IP rate limits and a honeypot; the Laravel URL is never exposed.
- Laravel purges caches with `POST /api/revalidate` (`x-revalidate-secret`, body `{"tags":["catalog:vps"]}`).

## SEO and quality

Per-page metadata, canonical URLs, Open Graph and Twitter cards, generated OG images (site + each product),
`sitemap.xml` (including CMS posts and articles), `robots.txt` (indexing only when `NELSIS_ENV=production`),
JSON-LD: Organization, WebSite with SearchAction, BreadcrumbList, Product/Offer lists from API plans, FAQPage,
BlogPosting. Verified: production build (66 prerendered routes), build with the API offline, axe-core WCAG 2.2 AA
audit on 17 pages in light and dark (0 violations), valid JSON-LD, one H1 per page.

Before launch, set: `NEXT_PUBLIC_SITE_URL` (domain), `NEXT_PUBLIC_PORTAL_URL` (checkout/sign-in), support
details and social links in the API's site config, real legal text, and the SLA uptime target once approved.

# Phase 03: Backend foundation (apps/api)

A Laravel 12 modular monolith with 25 business modules and 126 PostgreSQL tables. It has authentication with TOTP MFA for customers and staff, central problem+json errors, audit logging, queues, the double-entry ledger schema and the 15 public endpoints the website uses. Full details are in `apps/api/README.md`.

```bash
docker compose up -d postgres redis mailpit
cd apps/api && cp .env.example .env && composer install && php artisan key:generate
php artisan migrate --seed && php artisan serve          # API on :8000
cd ../web && NELSIS_API_URL=http://localhost:8000 NELSIS_API_SITE_KEY=<NELSIS_SITE_KEY> npm run dev
```

The website now reads the Laravel API instead of `apps/mock-api`. The mock stays available for front-end-only work.

Documents:
* `docs/database/migrations.md`: schema conventions, migration order, rollback strategy (expand/contract), seeders
* `docs/operations/backup.md`: backup and restore plan (WAL/PITR, RPO 15 min, RTO 4 h, drills)
* `docs/api/backend.openapi.json`: generated OpenAPI for all v1 endpoints (all v1 endpoints)

CI: `.github/workflows/api.yml` runs Pint, Larastan and Pest against PostgreSQL 16 and Redis 7.

# Phase 04: Authentication, identity and access management

Customer accounts, a separate admin console and team organisations are built end to end:

* **Laravel API:** `auth/*`, `staff/*`, `organizations/*`
* **Next.js:** `/login`, `/register`, `/account/*`, `/invite`, `/admin/*`, connected through a backend-for-frontend layer. API tokens stay in httpOnly cookies on the Next.js server and never reach the browser.

| Customer | Admin | Enterprise | Security |
|---|---|---|---|
| Registration, email verification, sign-in and sign-out, password recovery and change, TOTP MFA with recovery codes and trusted browsers, optional Google and GitHub sign-in, sessions, devices, login history, security alerts | Separate staff accounts and console, mandatory MFA, RBAC (roles and permissions), staff and role management, IP allowlists, staff activity log, session revocation, IP blocks | Organisations, team invitations, owner/admin/billing/technical roles, scoped access, ownership transfer, organisation-scoped API tokens, SSO architecture (schema and discovery; not active yet) | Argon2id hashing, rate limits, progressive account lockout, IP brute-force detection with automatic blocking, single-use and attempt-limited MFA challenges, keyed and rate-limited recovery codes, session idle timeouts |

```bash
docker compose up -d postgres redis
cd apps/api && php artisan migrate --seed && php artisan nelsis:staff:create you@company.com --name="You"
php artisan serve                                                     # API :8000
cd ../web && NELSIS_API_URL=http://localhost:8000 NELSIS_API_SITE_KEY=<NELSIS_SITE_KEY> npm run dev
# customer area: http://localhost:3000/register   admin console: http://localhost:3000/admin
```

**Tests**

* `cd apps/api && composer test` runs 111 Pest tests on PostgreSQL.
* `npm run e2e` runs 13 Playwright tests in Chrome through the website, the BFF and the API (registration with email verification, recovery, MFA, sessions, lockout, teams and invitations, staff enrolment and administration).

**Design:** `docs/security/identity-and-access.md`.

# Phase 05: Customer portal

A control panel at `/account` with 22 sections plus notifications. Every figure on it comes from the API, under `/api/v1/organizations/{organization}/…`.

* **Overview:** active services, outstanding balance, open tickets, domain expiry alerts, monthly spending chart with a breakdown by type, server status, upcoming invoices, recent transactions, email usage, recent tickets, notifications.
* **Services:** all services plus Hosting, VPS, VDS, GPU, Dedicated, SSL and Backups. Each service page has usage charts (24 h / 7 d / 30 d), IP addresses, GPUs, queued power operations and cancellation at period end.
* **Domains & email:** domain portfolio (expiry, auto-renew), DNS zone editor with validation, business email (SPF/DKIM/DMARC status, mailboxes, storage).
* **Billing:** overview with spending analytics; invoices (printable); payments; wallet (from the double-entry ledger); subscriptions (auto-renew).
* **Support, team, API and security:** support tickets (create, reply, close; internal notes never shown); team; API tokens with a reference; security center; profile.
* **Everywhere:** an organisation switcher, filters, search, sort, pagination, CSV export, status badges (text plus colour) and a mobile drawer menu.

Access is checked by the API on every call: membership, then the role permission, then the token scope. Each query is scoped to the organisation, and another organisation's ids return 404. Operations that need provider integrations are honest about it: power actions are queued for the operations team, registrar changes and online payments say they are not connected yet, and DNS zones show "pending" until a DNS provider publishes them.

```bash
cd apps/api && php artisan nelsis:demo-customer you@example.com   # local only: a labelled demo organisation with data in every section
# then sign in at http://localhost:3000/login
```

**Tests**

* `cd apps/api && composer test` runs 124 Pest tests, including 13 for the portal: isolation, roles, token scopes, actions, DNS validation, CSV and dashboard consistency.
* `npm run e2e` runs 20 Playwright tests, including 7 for the portal.

**Design:** `docs/portal/customer-portal.md`.

# Phase 06: Product catalog, packages and pricing engine

Every product, package and price is data, managed in the admin console under **Catalog & pricing**:

- categories, products and plans, each with a visibility setting (public, unlisted, hidden)
- typed package attributes for hosting, VPS/VDS/dedicated, GPU, email, SSL, backup and CDN
- configurable options (choose-one, quantity, yes/no) and add-ons
- billing cycles, setup fees, promotional price windows and promotions (codes or automatic, with stacking rules)
- regional and per-currency prices, tax rules
- per-location availability and capacity pools
- organisation contract prices and custom quote requests

On the public side:

| Page | What it does |
|---|---|
| `/order/{product}/{plan}` | Configuration wizard with a live price from the pricing engine |
| `/search` | Product search with specification filters |
| `/compare/plans` | Side-by-side comparison |
| `/recommend` | Package recommendation |
| `/account/quotes` | Customers accept quotes |

Nothing about provider availability or capacity is invented: capacity limits come only from pools staff confirm.

**Tests**

- Pest: 144 tests, including 20 for the catalog.
- Playwright: 24 tests, including 4 for the catalog.

**Design:** `docs/catalog/catalog-and-pricing.md`.

# Phase 07: Cart, checkout and order management

**Customer flow**
1. Browse, configure, add to cart
2. Sign in or register (the guest cart is kept)
3. Checkout: contact, company, billing address, payment method, Terms of Service
4. Payment, verified with the provider (never by the redirect)
5. Order paid
6. Provisioning
7. Activation

**Features**
- Carts with several services, domain registrations and domain transfers.
- One promotion code per cart, with tax and currency recalculated live.
- Order tracking under `/account/orders`.
- A state machine for pending → awaiting payment → paid → processing → provisioning → active, plus failed, cancelled and refunded.
- Idempotent checkout and payment, payment verification, and refunds that need two people.
- Admin order console under `/admin/orders`, with queues, manual provisioning, bank-transfer confirmation, holds, notes, refunds and the full order history.

**Payment methods**
- Account balance and bank transfer work today.
- SSLCommerz is built, but stays disabled until merchant credentials are entered and it has been verified in their sandbox.
- A development-only payment sandbox supports end-to-end tests.

**Tests**
- Pest: 176 tests, including 32 for ordering (duplicate requests, failed payments, retries, abandoned carts).
- Playwright: 27 tests, including 3 checkout journeys.

**Design:** `docs/orders/ordering-engine.md`.

# Phase 08: Billing, subscriptions and the financial engine

**What it does**
- **Invoices:** one-time, recurring, renewal, usage, order, deposit (add funds) and plan-change invoices.
  - Each has a gap-free number, a customer snapshot, line items with per-line tax and a tax breakdown, a currency, a status and a due date.
  - Each is generated as a PDF, can be downloaded, and is emailed when issued.
- **Subscriptions:**
  - Monthly to three-yearly plans are billed in advance and keep their anchor day.
  - Hourly servers are billed monthly in arrears from hourly usage records.
  - Metered extras are billed above an included quantity.
  - Plan changes are prorated, and scheduled changes are supported.
- **Account balance:** add funds (credited only after the provider confirms the payment), staff credits and reversals, auto-pay of renewals from the balance, and refunds with refund credit notes.
- **Late payment:** reminders (once per milestone), overdue status, a grace period, suspension, and a termination job that staff must confirm. Paying reinstates the service.
- **Tax, currencies and exchange rates:** currencies are managed in the console; exchange rates are used for reporting only.
- **Ledger and reports:**
  - An append-only double-entry ledger; corrections are reversals and credit notes.
  - Revenue analytics (MRR, ARR, churn, receivables aging) and a books integrity check.
  - Gateway statement reconciliation and CSV accounting exports.
- **Billing run:** one hourly job (`nelsis:billing:run`). It is timezone-safe and idempotent, so a repeated run never raises a second invoice or charge.

**Where to find it**
- Customer pages: `/account/billing/*` (invoice payment and PDFs, Add funds, subscription detail with plan change, billing settings).
- Staff finance console: `/admin/billing/*`.

**Tests**
- Pest: 200 tests, including 23 billing tests in `tests/Feature/Billing`.
- Playwright: 29 tests, including 2 billing journeys.

**Design:** `docs/billing/financial-engine.md`.

# Phase 09: Hosting control panels and automation

**What it does**
- **Panel adapters** for cPanel & WHM, Plesk and DirectAdmin, built on each panel's documented API, with a shared HTTPS client.
  - Every attempt is logged with secrets redacted.
  - Failures are classified (transient / permanent / configuration).
- **Automated hosting provisioning** for plans mapped to a panel package.
  - The account is created on a tested server and read back.
  - The order turns active only after the panel confirms it; a failed or unconfirmed create never shows as active.
- **Lifecycle:** suspension, reactivation and package changes from billing are sent to the panel. Termination always needs staff confirmation.
- **Retry queue:** every panel change is an idempotent queued operation, retried with backoff on transient failures. Staff can retry or cancel.
- **Customer hosting dashboard** (`/account/hosting/<id>`): usage, databases, FTP, DNS, SSL, backups, panel password, cPanel sign-in link, activity, and client accounts for resellers.
- **Staff hosting console** (`/admin/hosting`): servers (write-only encrypted credentials, live connection test), packages, accounts, operations with HTTP logs, signed webhooks, and step-by-step server moves.
- **Hook scripts** for panel-side changes: `docs/hosting/hooks`.

**Tests**
- Pest: 240 tests, including 40 hosting tests (orchestration, dashboard, adapter contract tests).
- Playwright: the hosting journey runs against a local stand-in WHM (`e2e/fake-whm`).

**Design:** `docs/hosting/control-panels.md`. The adapters have not been run against a live panel server from this environment; connect your servers and run the connection test first.

# Phase 10: VPS, VDS, GPU and dedicated server management

**What it does**
- **One control plane** over Proxmox VE, Hetzner Cloud, Hetzner Robot (dedicated), SolusVM 2 and Virtualizor. Each adapter offers only what its provider's documented API supports; the exact matrix is in `docs/compute/providers.md` and in the staff console.
- **Ordering:** a server step in the order wizard (name, operating system or GPU driver image, SSH keys). The order turns active only after the provider confirms the server.
- **Server dashboard** (`/account/servers/<id>`): power controls, reinstall and rescue (hostname typed back), snapshots, backups, firewall, reverse DNS, IPv4/IPv6, CPU/memory/disk/network charts, bandwidth, GPU allocation and driver, one-time root password, console where supported, activity.
- **Strict authorization, state machine, retries, rate limits, audit trail:** see the design notes. A provider rate limit pauses the account without using an attempt; an outcome that cannot be confirmed is never repeated automatically.
- **Staff console** (`/admin/compute`): provider accounts (write-only encrypted credentials, live connection test, image sync), plan profiles, servers, operations with every provider call logged and redacted, GPU inventory and images.
- **GPU:** models, physical devices, locked allocation, driver images, billing in `gpu_hours`, and an optional monitoring agent (`docs/compute/nelsis-agent.sh`) for utilisation.
- Nothing can run a command on a customer's host.

**Tests**
- Pest: 288 tests, including 48 compute tests (state machine, authorization, adapter contracts, provisioning, GPU).
- Playwright: the VPS journey runs against a local stand-in Proxmox (`e2e/fake-proxmox`).

**Design and provider matrix:** `docs/compute/providers.md`. **No adapter has been run against a live provider from this environment;** connect an account, press Test connection, and place a test order on a cheap plan first.

# Phase 11: Domain registration and DNS

**What it does**
- **Registrar-independent domain system** behind one adapter contract; DNSimple is the first adapter. Search, availability, TLD pricing, registration, renewal, transfer in (with EPP code), transfer out, contacts, name servers, DNS records (A, AAAA, CNAME, MX, TXT, NS, SRV, CAA), DNSSEC, WHOIS privacy, domain lock, auto-renew, expiry reminders, portfolio and bulk operations.
- **Never claims success it has not seen:** availability, registration, renewal and transfer are reported only after the registrar confirms them; an unclear outcome is never re-sent and goes to staff.
- **Registrar webhooks and sync jobs:** a webhook only triggers a re-read; `nelsis:domains:sync` reconciles every 15 minutes.
- **Staff console** (`/admin/domains`): registrar accounts (write-only credentials, connection test, one-time webhook URL), per-extension routing and capability flags, all domains, operations (re-check, abandon, retry, record a registrant change), webhook events.
- **Customer pages** (`/account/domains`): portfolio with bulk actions, and a domain page driven by what the registrar supports for that extension.

**Tests**
- Pest: 314 tests in total, 26 of them new domain tests against a stateful fake registrar (register, ambiguous outcomes, transfer, renewal, webhooks, DNS, authorization, bulk, checkout registrant rule).
- Playwright: 32 journeys; the registration journey runs against a local stand-in DNSimple (`e2e/fake-dnsimple`). Two specs (compute, domains) are timing-sensitive when two workers run at once and have each failed once under load while passing alone.

**Design, verified vs unverified facts:** `docs/domains/registrars.md`. **The DNSimple adapter has not been run against a live registrar from this environment;** test with a sandbox account first.

## Business email (Phase 12)

Mailbox hosting (Mailcow adapter) and transactional delivery (Postmark, SMTP relay) are separate adapter families. See
[docs/email/providers.md](docs/email/providers.md) for the evaluation, safety rules and what is not yet verified live.
Run the journey: `PGPASSWORD=nelsis DB_HOST=127.0.0.1 bash e2e/run.sh tests/email.spec.ts`.

## Payment gateways (Phase 13)

SSLCommerz, aamarPay, shurjoPay, Stripe and PayPal sit behind one gateway interface; a new provider is a class plus a seeder row. Every
provider starts in sandbox mode and can only go live from the production system after a confirmed sandbox payment, live credentials, a passing
live health check and a typed confirmation. See [docs/payments/gateways.md](docs/payments/gateways.md) for the evaluation, the rules
enforced in code and what is **not** verified live.
Scheduled: `nelsis:payments:reconcile` (10 min) and `nelsis:payments:health` (5 min). Console: Admin → Payments and Payment methods.

## Support, live chat, notifications and status (Phase 14)

Tickets with SLA and escalation, live chat (short polling), email/in-app/SMS/push/WhatsApp notifications, a knowledge base and a staff-declared
status page, with attachment scanning and anti-spam controls. See [docs/support/support-center.md](docs/support/support-center.md) for the design,
the rules enforced in code and what is **not** verified live (SMS, push and WhatsApp providers, ClamAV).
Scheduled: `nelsis:support:sweep` and `nelsis:status:announce` (every minute), `nelsis:notifications:scan` (hourly).
Console: Admin → Support tickets, Live chat, Service status, Knowledge base, Notifications.

## AI Cloud Copilot (Phase 15)

Customer, admin and infrastructure assistants behind a provider-independent adapter, with model/price configuration, versioned prompts, usage limits,
token-cost tracking, permission-scoped tools, knowledge-base retrieval, audit trails and human approval for every sensitive action. The AI can only
*propose*; there is no code path that runs a command on a server. See [docs/ai/ai-copilot.md](docs/ai/ai-copilot.md) for the rules and what is **not**
verified live (no real provider credentials were used). Console: Admin → AI copilot; customers: Account → AI assistant.

## Phase 16: Management ERP and business intelligence

KPI dashboard, module hub, CRM and multi-company, quotations, resellers, affiliate finance, approvals, reports with CSV export, security center, provisioning queue and database-backed system settings. See [docs/management/management-erp.md](docs/management/management-erp.md).

## Phase 17: Integrations and developer platform

Integration center (49 providers in 18 categories, encrypted write-only credentials, connection tests, capability detection, API-version tracking, health monitoring, logs, alerts, signed webhooks with a retry queue) and a customer developer portal (generated API reference, code examples, scoped and rate-limited keys, sandbox, OAuth 2 with PKCE, webhook management, usage and request logs). See `docs/integrations/integrations-developer-platform.md`, including its list of what is not verified against live providers.

## Phase 18: Cybersecurity, performance, SEO and advertising

A hardening pass with measured results and an honest list of what could not be verified. **Nothing here claims the system is free of vulnerabilities.**
Start with [docs/security/security-and-performance-report.md](docs/security/security-and-performance-report.md).

* Security: ASVS and API Top 10 self-assessments, a role × route RBAC matrix (1,542 denials, 640 grants), tenant isolation sweep (186 routes), MFA enforcement, secrets and dependency scanning, rate limits, secure headers, origin lock, backup/restore drill, incident runbook. See `docs/security/`.
* Performance: 176 foreign-key indexes, query budgets, public API caching with ETags, queue timeout/`retry_after` safety, load test, bundle and Lighthouse numbers. See `docs/performance/performance-report.md`.
* SEO: programmatic TLD pages, applied CMS redirects, og:image, clean sitemap and robots, a crawler (`scripts/ops/seo-audit.mjs`). See `docs/performance/seo-report.md`.
* Advertising: consent manager (Consent Mode v2), GTM/GA4/Ads/Meta tags after consent, server-side GA4 and Meta conversions after confirmed payment. **Off by default**; not verified against live accounts. See `docs/marketing/advertising-and-tracking.md`.
* Scripts: `scripts/security/*`, `scripts/ops/*`, `apps/web/scripts/bundle-report.mjs`, `infra/edge/*`, `.github/workflows/security.yml`.

## Phase 19: Full QA, production deployment and launch

**Production readiness is not declared.** The automated suites pass (663 backend, 62 browser, 20 front-end unit tests); the build is ready for **staging**. Eight blocking items remain (live provider verification, first container deployment, point-in-time recovery drill, PHP dependency audit, penetration test, production-scale load test, incident rehearsal). Start with [docs/qa/final-qa-report.md](docs/qa/final-qa-report.md).

* Brand: the supplied logo and favicon are applied (header, footer, auth, admin, account, OG image, favicons, invoice PDF). Colour tokens derive from the logo violet `#6927EE` and wordmark plum `#311646` (`packages/ui/tokens/source.mjs`, then `npm run tokens`).
* QA: [acceptance matrix](docs/qa/acceptance-matrix.md) for the 26 flows, raw results in `docs/qa/results/`. A Playwright domain-renewal step found and fixed a real portal bug.
* Deployment: `deploy/` (Dockerfiles, nginx, `docker-compose.prod.yml`, monitoring stack, scripts) and `.github/workflows/deploy.yml`. **Written and syntax-checked, never built or started here (no Docker daemon).**
* Documents: [production checklist](docs/deployment/production-checklist.md), [deployment guide](docs/deployment/deployment-guide.md), [infrastructure reference](docs/deployment/infrastructure.md), [database recovery](docs/operations/database-recovery.md), [monitoring](docs/operations/monitoring.md), [incident response](docs/operations/incident-response-guide.md), [admin manual](docs/manuals/admin-manual.md), [customer guide](docs/manuals/customer-guide.md).

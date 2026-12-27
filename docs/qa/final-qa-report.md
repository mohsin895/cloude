# NELSIS CLOUD: Final QA report (Phase 19)

Date: 24 Dec 2026 · Build under test: the repository state at the end of Phase 19 · Environment: single Linux sandbox, PostgreSQL 16, Redis 7, PHP 8.3, Node 22, Google Chrome. Raw results are in `docs/qa/results/`.

## 1. Verdict

**Production readiness is NOT declared.**

The automated acceptance suite passes completely (663 backend tests, 62 browser tests, 20 front-end unit tests, static analysis and style checks clean). That makes the build **ready for a staging deployment**. It does not meet the bar you set, "all critical acceptance tests pass", because several critical acceptance checks could not be executed in this environment or need things only the operator has (live provider accounts, the production host). They are listed in §6 as **blocking items**. Each has a concrete way to close it.

## 2. What was run, and the result

| Check | Result | Evidence |
|---|---|---|
| Backend tests (Pest: unit, feature, integration, API) | **663 passed, 0 failed, 0 skipped**, 7,672 assertions, 1,198 s | `results/pest-junit.xml`, `pest-summary.json` |
| Browser end-to-end (Playwright, Chrome, real Next.js → Laravel → PostgreSQL/Redis, fake providers) | **62 passed, 0 failed** (6.1 min) | `results/playwright-run.txt` |
| Web unit tests (Vitest) | 13 passed | run output |
| Design-system unit tests | 7 passed | run output |
| Type check (TypeScript, web) | clean | run output |
| Code style (Pint) | passed | run output |
| Static analysis (Larastan/PHPStan) | no errors | run output |
| Security tests (Pest `Security` suite: RBAC matrix, tenant isolation, hardening, route surface, queue safety, secrets in source) | 41 passed (959 assertions in Phase 18) | included above |
| Secret scan | 0 new findings; 3 new false positives reviewed and recorded | `docs/security/secrets-baseline.json` |
| Node dependency audit | 0 vulnerabilities | `npm audit --omit=dev` |
| **PHP dependency audit** | **not run**: no `composer.lock`, Packagist unreachable here | open item B5 |
| Database migration: fresh | 52 migrations, 231 tables, 2 s on empty PostgreSQL 16 | `results/migration-test.txt` |
| Database migration: rollback and re-apply on a populated database | `rollback --step=10` then `migrate`: 42 → 52, nothing pending, no errors | same |
| Backup restoration drill (encrypted logical dump → restore) | **passed**: 230 tables, 500,000 audit rows, content fingerprint equal, ledger balanced, no unvalidated foreign keys, 92.8 MB/s; wrong key decrypts nothing | `results/dr-drill-phase19.json` |
| Load test (production mode, `php -S` 4 workers, 32 connections, 15 s) | no errors, 100 % success. `/up` 140 req/s p50 226 ms p99 303 ms · `/api/v1/health` 101 req/s p50 320 ms p99 412 ms · public categories 46 req/s p50 730 ms p99 946 ms · catalog search 31 req/s p50 1.09 s p99 1.37 s | `results/load-test.jsonl` |
| Brand rollout (logo, favicons, colour tokens) | visually checked in Chrome, light and dark; 56 colour-contrast pairs pass in the token generator | screenshots, `packages/ui` |
| Deployment files | compose files validate (`docker compose config`), YAML/JSON parse, all shell scripts pass `bash -n`; release workflow YAML parses | see §5 |

Backend tests by area: Ai 59, Email 72, Identity 50, Compute 48, Payments 45, Hosting 40, Support 38, Orders 32, Integrations 31, Management 29, Domains 26, Billing 23, Catalog 20, Admin 16, Portal 14, Organizations 13, Marketing 11, Notifications 11, Status 10, Unit 8, plus cross-cutting integrity, infrastructure and public API tests.

### Defects found and fixed in Phase 19

1. **Renewing a domain from the customer portal failed in the browser** ("… is not in your account"). A signed-in customer who had never switched organisation sent no organisation to the cart, so the renewal ownership check could not pass. Fixed in the web cart layer (uses the customer's first organisation, as the portal does; the API still verifies membership). Found by the new Playwright renewal step; the API-level tests had not caught it because they pass the organisation explicitly.
2. **A stale admin test** asserted an element that the Phase 16 dashboard replaced. Test updated; the behaviour it protects (staff with `staff.manage` see the Staff menu) is still asserted.
3. A first run of the domain test timed out once under CPU contention (registrar operation polled late); it passed on every rerun and in the final full run. It is timing-sensitive on a 2-core machine.

## 3. Acceptance matrix, 26 requested flows

All 26 have automated coverage; see `docs/qa/acceptance-matrix.md` for the exact tests. Every flow passed. Honest limits of that coverage:

* Every provider call (payment gateways, registrar, hosting panels, Proxmox and other server backends, mailbox platform, AI model) was exercised against **fakes or sandboxes written from the providers' documented contracts**, never against a live provider.
* Duplicate payment callbacks and recurring billing runs are tested at API level only (they are server-side by nature).
* GPU ordering is tested for allocation, exclusivity and billing in the backend; there is no browser test that orders a GPU server.
* Provider failure recovery is tested as retry, back-off, gateway health removal and recovery, "refused then retried"; it has not been tested against a real provider outage.
* AI permission boundaries: tested that the assistant creates a ticket only after the customer confirms, that triage proposals change nothing until approved, and that execution policies and permissions apply to proposed actions.

## 4. Integrations: exact status

**Verified = tested in this build against a fake or documented sandbox contract. Nothing here has been run against a live production provider account.**

### Working (built, tested against fakes/contracts)

| Area | Integration | Notes |
|---|---|---|
| Payments | SSLCommerz, aamarPay, shurjoPay, Stripe, PayPal, bank transfer, wallet/credit, dev sandbox | Server-side verification only; replay-safe. aamarPay and shurjoPay have no documented refund API (manual refunds). Stripe and PayPal depend on the merchant's country eligibility. Sandbox refuses to boot in production. |
| Hosting panels | cPanel/WHM, Plesk, DirectAdmin | Account shown active only after the panel confirms. The browser test runs against a local stand-in for WHM. |
| Servers | Proxmox VE, Hetzner Cloud, Hetzner Robot, SolusVM 2, Virtualizor | Per-operation support matrix; unconfirmed operations are off. Browser test uses a Proxmox stand-in. GPU allocation is internal. |
| Domains | DNSimple registrar adapter (registration, renewal, transfer, DNS, contacts) | Confirmed by the registrar before any status change. Browser test uses a DNSimple stand-in. |
| E-mail | Mailcow (mailboxes), Postmark and generic SMTP (transactional) | Browser test uses a Mailcow stand-in. |
| AI | Anthropic Messages API and OpenAI-compatible adapters; scripted test double | Without a configured model the assistant says it is unavailable. |
| Platform | Integration center (encrypted credentials, connection tests, health, retry queue, alerts), developer platform (API keys, OAuth apps, webhooks, rate limits, request logs) | |
| Notifications | In-app, e-mail (SMTP/Postmark); SMS, push and WhatsApp channels exist | SMS, push and WhatsApp were exercised only through fake transports. |
| Marketing | Consent manager, Google Tag Manager/GA4 and Meta tags (off by default), GA4 and Meta server-side conversion sending | Never run against live Google or Meta. Google Ads server-side upload is not built. |

### Pending (not built, or built but waiting for something external)

* **Not built:** more registrars than DNSimple; payment providers beyond the five (Razorpay, Adyen, Mollie, Square, Paddle, 2Checkout were evaluated and left out because their contracts could not be verified); more mailbox platforms than Mailcow; Google Ads server-side upload; automated data migration between hosting panels; Prometheus application metrics export; DNS/CDN/WAF provider automation (rules are written, not applied).
* **Built but needs operator action before use:** live credentials for every provider (sandbox first, one low-value real transaction each), webhook registration at each provider, object storage bucket, SMTP account, DNS and certificates, WAF/CDN zone, GitHub `production` environment with required reviewers.

## 5. Deployment package: what it is and what is unproven

Delivered under `deploy/` plus `infra/edge/`, `.github/workflows/deploy.yml`: API and web Dockerfiles, nginx image and config (TLS, HSTS, rate limits, JSON logs), production compose (nginx, web, api, Horizon workers, scheduler, PostgreSQL with WAL archiving, Redis, certbot), env templates without secrets, monitoring stack (Prometheus, Alertmanager, blackbox, node/cAdvisor/Postgres/Redis exporters, Loki, Promtail, Grafana with a provisioned 13-panel dashboard and 11 alert rules), encrypted backup, base backup, restore-verify, deploy and rollback scripts, host provisioning script, CI/CD release pipeline (image build, Trivy scan, nginx test, manual-approval deploy, smoke test, automatic rollback).

**Never executed here:** no Docker daemon was available, so no image was built, no container started, `nginx -t` was not run, Prometheus/Alertmanager/Loki/Grafana configurations were not loaded by their programs, and the deploy/rollback/backup scripts were checked for syntax only. Treat the first staging deployment as the test of this package.

## 6. Blocking items before production (what "all critical acceptance tests pass" still needs)

| # | Item | Why it blocks | How to close |
|---|---|---|---|
| B1 | Container build and first deployment never run | The delivery mechanism is untested | Deploy to staging from CI; run `deploy.sh`, `rollback.sh`, `backup.sh`, `restore-verify.sh` there |
| B2 | No live provider verification (payments, registrar, panels, Proxmox/Hetzner, Mailcow, AI) | "Do not claim integration success without real verification" | Per provider: sandbox credentials → test connection → one real low-value transaction; record the result |
| B3 | Payment go-live check | Real money | Sandbox payment verified by the gateway, then live with explicit switch; reconcile one real payment and one refund |
| B4 | Point-in-time recovery never drilled | RPO ≤ 15 min is a design target only | Quarterly drill in `docs/operations/database-recovery.md` §5 on staging |
| B5 | PHP dependency audit not run | Unknown known-vulnerable PHP packages | Commit `composer.lock` from a connected machine; CI `security.yml` then audits it |
| B6 | No independent penetration test; WAF/DDoS rules never applied to a live zone | Controls are unproven against a real attacker | Third-party test before real card or bank flows; apply and verify `infra/edge` |
| B7 | Production-scale load test not done | Measured numbers come from a 2-core sandbox with PHP's built-in server | Load test staging on production-like hardware with FPM and cache; set capacity targets |
| B8 | Incident response never rehearsed | A paper plan | Hold the tabletop exercise (`docs/security/incident-response.md` §9) |

## 7. Limitations and remaining risks

**Limitations (known, accepted for now)**

* Content-Security-Policy still allows `'unsafe-inline'` for scripts and styles (nonce-based CSP is future work).
* Lighthouse mobile accessibility 96–97: open colour-contrast and label-content-name findings on some pages (Phase 18); performance 75–97, home-page LCP 1.1–3.8 s on the throttled lab profile.
* SEO audit: 46 of 49 crawled pages fully clean; three title/description length issues remain (`/compare` title, one blog title, one knowledge-base description).
* No application metrics in Prometheus; alerts cover availability, resources, database, Redis, WAL archive and certificates, not business KPIs.
* Single-host reference deployment: no high availability until PostgreSQL replication and a second app host are added.
* Demo content and the "Development preview" banner appear when the API runs the demo seed; production must not run the demo seeder (checklist item 17).
* OpenAPI export reports 62 documentation warnings (schemas inferred); the contract is accurate for the tested routes, descriptions can be improved.
* The browser tests share a 2-core machine; one registrar polling step is timing-sensitive under load.

**Risks**

| Risk | Impact | Mitigation |
|---|---|---|
| Provider contracts differ from the documentation used to write adapters | A provisioning or payment call fails in production | Sandbox/staging verification (B2, B3); ambiguous outcomes are never re-sent and show to staff |
| Loss of `APP_KEY` | MFA secrets and provider credentials unrecoverable | Two offline copies; restore guide checks it |
| Backups unverified on the real host | Data loss beyond RPO | restore-verify cron, quarterly drill |
| Redis is the queue/session store with `noeviction` | Full Redis stops writes | Memory alert at 85 %; size for peak |
| Registrar, gateway or panel outage | Orders stay pending; customers wait | Retry queue, gateway health removal, status page; staff runbook |
| Legal and tax configuration (VAT/tax rules, terms, privacy policy, refund policy wording) was not reviewed by a lawyer or accountant | Compliance exposure | Professional review before launch |
| Single-region, single-host start | Outage on host failure | Replica and second app host; documented in §9 of the deployment guide |

## 8. How to reproduce

```bash
# Backend (never two Pest runs at once; never migrate:fresh the test DB)
cd apps/api && DB_DATABASE=nelsis_test PGPASSWORD=nelsis DB_HOST=127.0.0.1 vendor/bin/pest
# Browser suite (migrates its own database, builds the site, starts fake providers)
bash e2e/run.sh
# Static checks
cd apps/api && vendor/bin/pint --test && vendor/bin/phpstan analyse --memory-limit=1G
cd apps/web && npx tsc --noEmit -p . && npx vitest run
# Backup drill and migration test
bash scripts/ops/dr-drill.sh
```

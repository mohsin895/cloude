# NELSIS CLOUD — Phase 18 security and performance report

**Date:** 2026-12-24 · **Scope:** hardening of the whole platform (Laravel API, Next.js website, edge configuration, advertising and tracking) · **Method:** automated tests, scans and measurements in a shared sandbox, plus code review.

> **This report does not claim the system is free of vulnerabilities, and no one should read it that way.** It lists what was tested, what was found and fixed, what was measured, and what could not be verified here. An independent penetration test is still required before launch.

## 1. Summary

* **Fixed real problems:** an ID-existence oracle (authorization ran after route-model binding), a default public `/storage` route, missing web security headers, API responses that no CDN could cache, a queue configuration that could run a job twice and kept payment jobs on unsupervised queues, 176 unindexed foreign keys, CMS redirects that were never applied, no Open Graph image anywhere, a sitemap that listed `noindex` pages, orphaned landing pages, a development secret shipped in earlier zips, a debug-on example environment file, and a path by which an exception message could carry an ad-API secret.
* **Measured:** 1,542 + 640 role/route authorization checks, 186 cross-organization and 416 customer-on-staff checks, 0 known npm vulnerabilities, 132 secret-scan candidates all reviewed, a backup/restore drill, index speed-ups of 29.9× to 154.8×, bundle and Lighthouse numbers, a 54-URL SEO crawl and a real-browser consent test.
* **Could not be verified here (stated, not hidden):** PHP dependency audit (no lock file, Packagist unreachable), WAF/DDoS rules on a live edge, nginx configuration syntax, point-in-time recovery, production-scale load, any live Google or Meta account, Google Ads server-side upload (not built).

## 2. Security results

| Area | Result | Evidence |
|---|---|---|
| OWASP ASVS 4.0.3 L2 self-assessment | 57 controls: 35 verified, 10 implemented, 7 partial, 4 not verified, 1 finding | `asvs-assessment.md` |
| OWASP API Top 10 (2023) | 5 verified, 1 verified by configuration, 4 partial; 5 findings fixed | `api-security-assessment.md` |
| RBAC | 1,542 denials and 640 grants over all roles and permission routes; no deviation | `rbac-test-results.md` |
| Tenant isolation | 186 cross-organization routes all 404; 416 customer-on-staff denied | same |
| MFA for privileged roles | every staff permission route blocked without MFA; cannot be disabled in production | `RbacMatrixTest` |
| Dependency scan | `npm audit`: 0 known vulnerabilities (web and workspace). **PHP: not run** | `scripts/security/scan-dependencies.sh` exits 2 instead of reporting clean |
| Secrets scan | `detect-secrets`: 132 candidates, all reviewed false positives, 0 new; PHP test over 803 files | `secrets-baseline.json`, `SecretsInSourceTest` |
| Rate limiting | named limiters for auth (20/min per IP, 10/min per email), checkout 10/min, payments 30/min, forms 20/h, pricing, catalog, domain check; tested | `HardeningTest` |
| WAF, DDoS | declarative rules, origin lock middleware (tested), black-box checker; **not applied to a live edge** | `waf-ddos.md` |
| Secure headers | CSP, HSTS, frame, nosniff, referrer, permissions, COOP/CORP on web and API; verified in a built site | `e2e/tests/security-headers.spec.ts`, Vitest |
| Audit logs | present, restored intact in the drill; off-host immutable copy not configured | ASVS V7 |
| Encryption | every secret-looking column is encrypted or hashed (enforced by a test); MFA secrets unreadable with a wrong key | `HardeningTest`, drill |
| Backup verification, DR | logical drill passed (230 tables, 500,000 rows, fingerprints equal, 3.2 s restore); PITR **not** tested | `disaster-recovery.md` |
| Incident response | runbook written, **not rehearsed** | `incident-response.md` |

**Accepted risks (documented):** CSP keeps `'unsafe-inline'` for scripts because Next.js static pages need it and a nonce policy would make every page dynamic. Argon2id uses framework defaults. A single `APP_KEY` protects all encrypted data and has no tested rotation procedure.

## 3. Performance results

| Measure | Result |
|---|---|
| Index: read one conversation's messages | 36.38 ms → 0.235 ms (154.8×) |
| Index: delete a conversation | 50.562 ms → 1.689 ms (29.9×) |
| Query budgets | 9 public endpoints pinned at 3–9 queries |
| Public API caching | allow-listed `s-maxage` + ETag; 304 verified; auth/writes never cached |
| Queue safety | 10 job classes: timeouts declared, supervised queues, timeout < `retry_after` |
| Load (sandbox, uncached origin) | 49–119 req/s per endpoint at 32 connections, p50 263–672 ms; not production capacity |
| JavaScript per page | 235–271 kB gzip; Three.js (≈237 kB) lazy, not on any tested route |
| Lighthouse mobile (median of 3) | performance 75–97, accessibility 96–97, best practices 100, SEO 100; LCP ≈0.9 s on most pages, home 1.1–3.8 s across two runs; CLS ≤ 0.005; TBT 187–647 ms |

Details and caveats: `docs/performance/performance-report.md`.

## 4. SEO results

54 → 49 sitemap URLs (unpublished legal pages removed); pages with no detected problem 15 → 46 of 49; orphans 10 → 0; broken internal links 0; og:image added everywhere; redirects applied; programmatic TLD pages from real pricing. Details: `docs/performance/seo-report.md`.

## 5. Advertising and tracking results

Off by default. Consent banner with equally weighted Reject/Accept, Consent Mode v2 defaults denied, tags only after consent, withdrawal removes tags; checked in Chrome (no Google/Meta request before consent or after rejection). Server-side GA4 and Meta conversions after confirmed payment only, consent-gated, hashed identifiers, de-duplicated by event ID, retried with backoff; 11 tests with faked HTTP. **Not verified against live Google or Meta; Google Ads offline upload not built.** Details: `docs/marketing/advertising-and-tracking.md`.

## 6. Test totals

| Suite | Result |
|---|---|
| API (Pest, PostgreSQL), full run | 662 passed, 1 failed, 7,667 assertions, 1,245 s |
| The one failure | `CatalogAdminTest` price history: a promotion and a regular price that start in the same second were returned in arbitrary order. A real latent bug in `PriceBook` (the index migration made the test fast enough to hit it every time). Fixed with a deterministic tie-break (promotion wins). Catalog 20, Orders 32, Billing 23, Payments 45, Public API 9 tests pass after the fix. **The full suite was not re-run after this one-line fix** |
| New in Phase 18 | Security 41 tests / 959 assertions, Marketing 11 tests / 118 assertions, plus the above |
| Larastan (phpstan) | no errors |
| Pint | passed |
| Web | `tsc --noEmit` clean; Vitest 13 tests (consent cookie, Consent Mode, CSP, metadata); production build succeeds |
| Playwright | `security-headers.spec.ts` 8 passed. The earlier journey specs were not re-run in this phase |

## 7. Before go-live (owner needed)

1. Commit `composer.lock`; run `composer audit` in CI.
2. Independent penetration test.
3. Apply and test the edge configuration on a real account; run `verify-edge.sh` and an external load test.
4. PITR drill on production data; monthly restore drill; key escrow check.
5. Rehearse the incident runbook (five tabletop scenarios).
6. Legal owner updates the privacy policy before tracking is enabled; confirm Google/Meta connections with their own test tools.
7. Fix the open accessibility findings (color contrast, label-content-name mismatch) and the three long titles/descriptions.
8. Real-user monitoring for Core Web Vitals.

## 8. How to repeat the measurements

```
# API tests (alone, never two at once)
cd apps/api && DB_DATABASE=nelsis_test PGPASSWORD=nelsis DB_HOST=127.0.0.1 vendor/bin/pest
# Web unit tests
cd apps/web && npx vitest run
# Secrets and dependencies
bash scripts/security/scan-secrets.sh ; bash scripts/security/scan-dependencies.sh
# Backup/restore drill, index benchmark
bash scripts/ops/dr-drill.sh ; bash scripts/ops/index-benchmark.sh
# Build and measure the site
cd apps/web && NELSIS_ENV=production NELSIS_API_URL=<api> NEXT_PUBLIC_SITE_URL=<url> npx next build && npx next start -p 3100
node scripts/bundle-report.mjs http://localhost:3100 out.json
node ../../scripts/ops/lighthouse.mjs http://localhost:3100 out.json 3 mobile
node ../../scripts/ops/seo-audit.mjs http://localhost:3100 out.json
node ../../scripts/ops/consent-check.mjs http://localhost:3100 out.json   # needs tracking settings on
# Edge
bash infra/edge/verify-edge.sh https://www.example.com https://origin-host
# E2E
PGPASSWORD=nelsis DB_HOST=127.0.0.1 bash e2e/run.sh tests/security-headers.spec.ts
```

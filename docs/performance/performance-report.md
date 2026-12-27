# Performance report

**Phase 18 · 2026-12-24.** All numbers were measured in a shared sandbox (2 vCPU, PostgreSQL, Redis, API and load generator on the same machine). They show *relative* effects of changes and catch regressions. They are **not** production capacity, and Lighthouse lab scores are not what real users will see. Raw results are in this folder and in `docs/security/`.

## 1. Database indexing (measured)

An audit of every foreign key found 176 without a leading index (PostgreSQL does not create one automatically). A migration (`2027_02_01_000100_index_foreign_keys`) adds them as btree indexes named `fk_<table>_<column>`; `DatabaseIndexTest` fails when a new foreign key ships without one, apart from reviewed exemptions (lookup tables, audit-actor pointers such as `created_by`, tiny link tables).

Benchmark (`scripts/ops/index-benchmark.sh`, median of 15 `EXPLAIN ANALYZE` runs, 20,000 conversations × 500,000 messages):

| Query | Before | After | Change |
|---|---|---|---|
| Messages of one conversation | 36.38 ms | 0.235 ms | 154.8× faster |
| Delete one conversation (cascade) | 50.562 ms | 1.689 ms | 29.9× faster |

Cost not measured: slower writes and more disk for 176 indexes. Check write-heavy tables (`audit_logs`, `api_logs`, messages) on production-size data; remove an index that `pg_stat_user_indexes` shows unused after a month.

## 2. Queries

`QueryBudgetTest` pins the query count per public endpoint with the seeded catalogue, so an N+1 regression fails the build: site 3, categories 9, plans 9, TLDs 4, locations 5, FAQs 3, status 5, posts 5 queries. Per-request cost in-process was 6–45 ms with 1–7 queries and 1–13 ms of database time, so framework bootstrap, not SQL, dominates; caching in front is the main lever.

## 3. Caching

* **HTTP/CDN:** anonymous catalogue endpoints now send `Cache-Control: public` with `s-maxage` (site 600… status 15 s; allow-list in `config/nelsis.php`) and an ETag; a matching `If-None-Match` returns 304 (`HardeningTest`). Everything else, including every authenticated or write response, is `no-store, private`. Before this phase *every* API response was `no-store`, so no CDN could help.
* **Next.js:** static generation with revalidation (`revalidate` per page, tag revalidation from the API webhook). Sitemap and TLD pages regenerate hourly; the root layout reads the tracking config with a 120 s revalidate and does not make pages dynamic (the build output still lists them as static).
* **Redis application cache:** settings and catalogue lookups use Laravel's cache; no change in this phase.

## 4. Queues

Found by audit and fixed: `retry_after` was 90 s while jobs could run 180–300 s, so a slow job could be started a second time while still running. Payment refunds and fulfilment jobs sat on default or unsupervised queues. Now: default `retry_after` 330 s; a `redis_long` connection (1,860 s) for the `reports` supervisor; explicit `$timeout` and queue routing on 10 job classes; `QueueSafetyTest` fails if a job lacks a timeout, runs on an unsupervised queue, or has a timeout ≥ `retry_after`.

## 5. Load test (sandbox only)

PHP built-in server with 4 workers, OPcache and cached config, production mode, rate limit multiplier 1000, a custom generator on the same two CPUs, 32 concurrent connections, 12 s per endpoint.

| Endpoint | Requests/s | p50 | p99 |
|---|---|---|---|
| `/public/site` | 119.3 | 262.7 ms | 653 ms |
| `/public/categories` | 49.2 | 672 ms | 1,540 ms |
| `/public/categories/shared-hosting/plans` | 74.6 | 439 ms | not recorded |
| `/public/tlds` | 92.1 | 354 ms | not recorded |
| `/public/status` | 254 | — | 96 % of responses were 429: its own limiter was not scaled by the multiplier, so this row measures the limiter, not the endpoint |

What this tells you: uncached origin throughput is modest, so serve the public catalogue from the CDN (section 3), and put PHP behind FPM/Octane with more cores for production sizing. What it does not tell you: capacity with a real web server, network, or database on its own host. A scenario with the production limiter active was not measured (the load tool read 0 bytes from the built-in server; the custom generator was used for the numbers above). Re-run `/tmp`-style tests with k6 or autocannon against a staging environment before launch.

## 6. Next.js, bundle and Core Web Vitals

Production build (Next 16.5.3, Turbopack), compile 18–48 s on this machine.

**Bundle** (`apps/web/scripts/bundle-report.mjs`, `bundle-report.json`): 115 static JS files, 3,170.8 kB raw / 999.3 kB gzip in total. JavaScript actually loaded per route (gzip): home 270.9 kB (19 scripts), pricing 265.0, domains 263.9, TLD page 263.3, blog and FAQ 260.1, login 235.2. Three.js (≈237 kB gzip) is **not** in any of these: the globe is loaded lazily (`InfraGlobeLazy`). About 235 kB is the shared framework and design-system baseline on every page. Further reduction needs removing or splitting that baseline, which was not attempted.

**Lighthouse** (`scripts/ops/lighthouse.mjs`, mobile emulation, simulated slow-4G / 4× CPU throttling, median of 3, production build, `lighthouse-mobile.json`):

| Page | Perf | A11y | Best practices | SEO | LCP | CLS | TBT |
|---|---|---|---|---|---|---|---|
| `/` | 75 | 97 | 100 | 100 | 3,764 ms | 0 | 647 ms |
| `/pricing` | 89 | 96 | 100 | 100 | 954 ms | 0 | 451 ms |
| `/domains` | 94 | 96 | 100 | 100 | 917 ms | 0.005 | 284 ms |
| `/domains/tld/com` | 96 | 96 | 100 | 100 | 958 ms | 0.001 | 229 ms |
| `/blog/vps-vs-vds-which-to-choose` | 97 | 96 | 100 | 100 | 924 ms | 0.003 | 187 ms |
| `/faq` | 93 | 96 | 100 | 100 | 921 ms | 0.001 | 304 ms |

**Read this with care.** An earlier run of the same build (with robots.txt in non-production mode, so SEO scored 66 for "not crawlable") gave home 87 with LCP 1,090 ms and TBT 494 ms, so the home page's 75 / 3.8 s is partly measurement noise on a shared CPU; the honest statement is "home LCP between 1.1 s and 3.8 s in this lab, to be confirmed on real hardware". Most pages sit near 0.9–1.0 s LCP. Total Blocking Time (190–650 ms) is the weakest metric: it comes from the 260 kB JavaScript baseline. Lab tests cannot give INP; use field data (CrUX, RUM) after launch.

**Accessibility findings still open** (Lighthouse, every page): `color-contrast` (some text/background pairs below WCAG AA) and `label-content-name-mismatch`. Not fixed in this phase; they need design-token review.

## 7. Images, lazy loading, CDN

The site ships no raster photography (vector illustrations, SVG, generated OG image), so `next/image` optimisation has nothing to optimise yet; `next.config.ts` configures AVIF/WebP and remote patterns for when content images are added. Lazy loading: the 3D globe loads on demand. CDN: `NEXT_PUBLIC_CDN_URL` sets `assetPrefix`; CDN rules for caching and origin lock are in `infra/edge/cloudflare-waf.json`. Not tested against a real CDN.

## 8. Not done

Real-user monitoring, INP, production-size database tests, a PHP-FPM/Octane benchmark, a limiter-active load scenario, image pipeline for future photography.

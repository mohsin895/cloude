# Technical SEO report

**Phase 18 · 2026-12-24.** Crawler: `scripts/ops/seo-audit.mjs` against the production build (`seo-audit.json`). It reads what the server sends. It says nothing about rankings.

## Crawl results

| | Before fixes | After fixes |
|---|---|---|
| URLs in the sitemap | 54 | 49 |
| Pages with no problem found | 15 | 46 |
| Orphan pages (nothing links to them) | 10 | 0 |
| Broken internal links | 0 | 0 |

Checks per page: HTTP 200, title length, meta description length, exactly one `<h1>`, self-referencing canonical, not noindex, no sitemap/robots contradiction, `<html lang>`, Open Graph title and image, valid JSON-LD.

## Fixed in this phase

1. **No `og:image` on any page** (the root image file was not inherited once pages set their own Open Graph). Every page now carries OG and Twitter images.
2. **Unpublished legal pages were `noindex` but listed in the sitemap.** The sitemap now lists a legal page only when the CMS says it is published.
3. **Ten programmatic TLD landing pages had no internal links.** The TLD price table now links each priced extension to its page.
4. **Descriptions over 160 characters** (TLD pages 185–188, home 175) are cut at a word boundary by `clampDescription`.
5. **CMS redirects were stored but never applied.** `proxy.ts` now applies them (same-site targets only, ignores self-redirects, keeps the last good rules if the API fails). Checked live: a valid rule returned 301 to `/pricing`; a rule pointing to an off-site address was refused.
6. **Sitemap `lastModified` was the build time for every page.** Removed where no real date exists (a fake date teaches crawlers to ignore the field).
7. **`robots.txt`** now also disallows account, auth, cart, checkout, search, order, payment and token pages in production. Non-production deployments block everything (this is why a Lighthouse run against a non-production build reports "not crawlable").

## Added

Programmatic landing pages `/domains/tld/<tld>` generated from real TLD pricing (price, renewal, transfer, privacy facts; `Product`/`Offer` JSON-LD; `noindex` and out of the sitemap when no price exists), dynamic metadata with canonical on every page, Organization/WebSite/Breadcrumb/FAQ/BlogPosting structured data (earlier phases), sitemap with TLD pages.

## Still open (content, not code)

* `/compare` title is 76 characters and the SPF/DKIM/DMARC blog post title is 91 (search results will truncate them).
* `knowledge-base/cannot-send-email` description is 45 characters (too thin).
* No evidence yet that Search Console accepts the structured data; run Google's Rich Results Test on a deployed URL.
* Blog optimisation beyond metadata (reading time, related posts, author pages) was not built.

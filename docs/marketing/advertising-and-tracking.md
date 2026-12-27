# Advertising, analytics and consent

**Status:** built and tested up to the boundary of Google and Meta. **Nothing here has been verified against a live Google or Meta account.** Treat "works" as "sends the documented payload, handles documented errors, and respects consent", not as "events appear in reports".

## Switched off by default

`tracking.enabled` is false. With it off, or with no IDs set, the website loads no Google or Meta script, shows no banner, the CSP lists no ad host, and the server sends nothing. Staff turn it on through the settings API, group `tracking` (permission-checked and audited like other settings; there is no dedicated admin screen yet). IDs are validated by pattern: `GTM-…`, `G-…`, `AW-…`, numeric pixel.

## What runs where

| Piece | Where | Notes |
|---|---|---|
| Consent banner and preferences | `apps/web/components/consent/ConsentManager.tsx` | Cookie `nc_consent` = `v1.a<0|1>.m<0|1>`, six months. Reject and Accept are the same size. "Cookie preferences" in the footer reopens it. Unknown cookie values count as "not asked" |
| Google Consent Mode v2 | same | Default **denied** for ad_storage, ad_user_data, ad_personalization, analytics_storage; updated on each choice |
| GTM, GA4, Google Ads tags, Meta Pixel | browser, after consent only | If a GTM container is configured it is used and GA4/Ads are expected to be configured inside it; otherwise `gtag.js` loads GA4 and Ads. Pixel loads only with marketing consent |
| Withdrawal | browser | Known tracking cookies deleted, page reloads so no withdrawn tag stays loaded |
| CSP | `lib/security-headers.ts` | Ad hosts are allowed only when the deployment sets `NELSIS_CSP_ADS=1` |
| Browser purchase event | order page, only when the order is **paid** per the API | `eventID = purchase_<orderId>`, once per browser session |
| Server-side conversion | `apps/api` `ConversionTracker`, `SendAdConversion` job | Created when payment is confirmed (never from a redirect). GA4 Measurement Protocol and Meta Conversions API. Same event ID as the browser event so each platform de-duplicates |

## Consent rules in the server

* The checkout form never carries tracking data. The server action reads the visitor's own cookies and sends `consent`, the GA client ID (analytics consent), `_fbp`/`_fbc` (marketing consent) and the page URL. The API validates every field against a strict pattern and rejects extra keys.
* GA4 is sent only with analytics consent; Meta only with marketing consent. No consent object, no conversion row, no HTTP call.
* Meta receives SHA-256 hashes of normalised email, phone and country, plus IP and user agent captured at checkout. GA4 receives no personal identifiers.
* Sandbox connections use GA4's `/debug/mp/collect` (validation only, records nothing) and Meta's `test_event_code`.
* `ads:validate-ga4 {connection}` sends one sample purchase to the debug endpoint and records pass/fail on the connection; the Integration Center cannot health-check a write-only API otherwise. Production enablement should require a pass.

## Retry and failure behaviour

4xx and GA4 validation messages are final failures. 429, 5xx and network errors retry with backoff 30 s, 2 min, 10 min, 30 min (5 attempts). If the queue is down at payment time the payment still succeeds and `ads:resend-pending` (every 10 minutes) re-queues rows older than 10 minutes and expires them after 3 days. Verified with faked HTTP in `ConversionTrackingTest` (11 tests) and in Chrome (`docs/performance/consent-check.json`).

## Measured in Chrome (`scripts/ops/consent-check.mjs`, test IDs, ad hosts blocked)

| Scenario | Requests to Google/Meta | Cookie |
|---|---|---|
| First visit, no choice | none | none |
| Reject all (then another page) | none | `v1.a0.m0` |
| Accept all | GTM script, Meta pixel script | `v1.a1.m1` |
| Analytics only | GTM script, **no** Meta | `v1.a1.m0` |
| Accept, then withdraw from the footer | none after reload; 0 injected tags; `fbq` undefined | `v1.a0.m0` |
| Tampered cookie value | none; banner shown again | — |

## Not done, on purpose

* **Google Ads offline conversion upload** (needs OAuth, a developer token and gclid capture and storage). Browser Google Ads tags work after consent; server-side Ads is not implemented and is not claimed.
* TikTok, LinkedIn and other platforms.
* A consent record per visitor on the server (the cookie is the record; a regulator may expect a log of consent versions).
* Region-specific consent behaviour. One strict global policy is used.
* The privacy policy text: it is managed in the CMS and must be updated by the legal owner to list these cookies, the processors (Google, Meta) and the server-side transfer. Until it is published, switch tracking on only after that review.

# API security assessment (OWASP API Security Top 10, 2023)

**Phase 18 · 2026-12-24.** Self-assessment with automated tests. Not an independent penetration test. It does not show that the API is free of vulnerabilities.
Surface: 713 routes under `/api/v1`; 31 public, 199 customer organization routes, the rest staff, auth, webhook and agent routes (classified by `RouteSurfaceTest`).

| Risk | Status | What was tested or reviewed | Gaps |
|---|---|---|---|
| **API1 Broken object-level authorization** | Verified | 186 customer routes with `{organization}` called with another organization's token: all return 404 (`TenantIsolationTest`). Staff resource routes check per-resource permission before binding (`RbacMatrixTest`) | Object-level checks inside a single organization (e.g. member A reading member B's private ticket) rely on policies tested module by module, not by a generic sweep |
| **API2 Broken authentication** | Verified | Lockout, generic responses, single-use MFA challenge, token scopes (Phase 04 + `TenantIsolationTest`) | No breached-password check |
| **API3 Broken object-property-level authorization** | Partial | `$hidden` on credential models asserted (`HardeningTest`); mass-assignment limited by `$fillable` | No automated response-schema diff proving no route returns an extra private field |
| **API4 Unrestricted resource consumption** | Verified (config) | Named limiters on auth, checkout, payments, forms, pricing, catalog, domain check; `RateLimit-*` multiplier test; queue job timeouts below `retry_after` (`QueueSafetyTest`); page sizes capped (`min(100, per_page)`) | Limits are per-IP/user in Redis. DDoS volume is for the edge (see `waf-ddos.md`), not verified |
| **API5 Broken function-level authorization** | Verified | 1,542 role×route denials, 416 customer-on-staff denials, MFA-less staff blocked on all permission routes | — |
| **API6 Unrestricted access to sensitive business flows** | Partial | Checkout 10/min, payment 30/min, idempotency keys, expected-total check, ad-conversion dedupe | No bot-detection on signup/checkout; CAPTCHA not integrated |
| **API7 Server-side request forgery** | Partial | Outbound hosts are fixed per provider; admin-entered base URLs are not range-checked | Add private-range and metadata-IP blocking for admin-entered URLs |
| **API8 Security misconfiguration** | Verified | Headers, `no-store` default, debug/sandbox boot guards, `/storage` route removed, `X-Powered-By` removed, CORS/origin guard (`HardeningTest`, `RouteSurfaceTest`) | `GET /api/v1/health` is unauthenticated (low). `sanctum/csrf-cookie` route remains although cookie auth is unused (low) |
| **API9 Improper inventory management** | Verified | OpenAPI exported from the code (`docs/api/backend.openapi.json`); `RouteSurfaceTest` fails when a route has no declared actor or when a public route is outside the cache allow-list; public GET allow-list is explicit | Old API versions: only `v1` exists |
| **API10 Unsafe consumption of APIs** | Partial | Provider responses are parsed defensively; GA4/Meta replies: 4xx final, 5xx/429 retried, validation messages treated as failure (`ConversionTrackingTest`); secrets stripped from exception messages | Provider response size limits not enforced everywhere |

## Findings from this phase (all fixed unless stated)

1. **ID-existence oracle:** authorization ran after route-model binding. Fixed by guard priority; regression test.
2. **Public responses were `no-store`:** no CDN could cache the catalogue. Fixed with an allow-list and ETags (`PublicCache`); tested for 304 and for no caching on auth/writes.
3. **Local disk `/storage/{path}` route** enabled by default. Removed.
4. **Queue duplicate-execution risk:** `retry_after` 90 s with job timeouts of 180–300 s; payment and fulfilment jobs on the default/unsupervised queue. Fixed and tested.
5. **Conversion-API secret leakage path:** a network exception message includes the request URL (with the GA4 `api_secret`). The job now throws a message without it; tested.
Not fixed: the items in the Gaps column above.

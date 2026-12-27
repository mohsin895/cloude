# OWASP ASVS 4.0.3 assessment (Level 2 target)

**Phase 18 · Assessed 2026-12-24 · Scope:** `apps/api` (Laravel 12), `apps/web` (Next.js 16), the edge configuration in `infra/edge`.
**This is a self-assessment by the people who built the system.** It is not an independent penetration test and it does not certify ASVS compliance. No statement here means the system has no vulnerabilities.

## How to read the status column

| Status | Meaning |
|---|---|
| **Verified** | An automated test or a measured check in this repository proves it. The evidence column names it. |
| **Implemented** | The control exists in code and was reviewed, but no dedicated automated test covers it. |
| **Partial** | Some of the requirement is met. The gap is stated. |
| **Not verified** | Not assessed, or cannot be assessed in this environment (needs production infrastructure, a live provider, or an external tester). |
| **N/A** | The system has no such feature. |

Counts (57 controls in the tables below): Verified 35 · Implemented 10 · Partial 7 · Not verified 4 · Finding 1 (a shipped dev secret, fixed in tooling). ASVS Level 2 has about 280 individual requirements; this document groups them into controls and does not walk each requirement.

## V1 Architecture, design, threat modelling

| Control | Status | Evidence / gap |
|---|---|---|
| Authorization is enforced on the server for every route, with one deny-by-default path | Verified | `RouteSurfaceTest` classifies all 713 `/api/v1` routes by actor and fails if a route has none; `RbacMatrixTest` |
| Authorization runs before route-model binding, so IDs cannot be probed | Verified | Found and fixed in this phase: with the old order a staff user without permission got 404 for a missing ID and 403 for an existing one. `bootstrap/app.php` now prioritises the guards before `SubstituteBindings`; `RbacMatrixTest` per-resource checks |
| Trust boundaries documented (browser → BFF → API → database / providers) | Implemented | `docs/security/identity-and-access.md`, `docs/operations` |
| Threat model per feature | Partial | Per-phase security notes exist; there is no single STRIDE document |

## V2 Authentication

| Control | Status | Evidence / gap |
|---|---|---|
| Passwords hashed with Argon2id | Implemented | `config/hashing.php` default `argon2id`; parameters are PHP defaults and were not tuned to a target hash time |
| Lockout and throttling on login and MFA | Verified | Phase 04 tests; limits in `docs/security/identity-and-access.md` (5 failures lock 15 min, doubling to 6 h) |
| Generic responses for unknown accounts | Verified | Phase 04 tests |
| MFA available to customers (TOTP, recovery codes) | Verified | Phase 04 tests |
| MFA mandatory for every staff account, in production it cannot be switched off | Verified | `RbacMatrixTest`: MFA-less staff are refused on every permission route; test proves `STAFF_MFA_REQUIRED=false` is ignored in production |
| MFA secrets encrypted at rest | Verified | `HardeningTest`: ciphertext in the database, wrong `APP_KEY` cannot decrypt |
| Password breach-list check (ASVS 2.1.7) | Not verified | No check against a breached-password list was found; length and complexity rules exist |
| Credential recovery does not reveal the account | Verified | Phase 04 tests |

## V3 Session management

| Control | Status | Evidence / gap |
|---|---|---|
| Browser never holds an API token; cookies httpOnly, SameSite=Lax | Implemented | Phase 04 design. Cookie flags on a live HTTPS deployment were not checked here |
| Tokens revocable, expire, scoped by actor | Verified | `TenantIsolationTest` token-scope test; Phase 04 tests |
| CSRF | Verified | The API has no cookie authentication; server actions check origin; `OriginGuard` rejects cross-origin state-changing requests (HardeningTest) |

## V4 Access control

| Control | Status | Evidence / gap |
|---|---|---|
| Role × route denial: every role, every permission route | Verified | 1,542 negative checks, all denied (`RbacMatrixTest`) |
| Granted roles actually work | Verified | 640 positive checks |
| Cross-organization isolation (IDOR) | Verified | 186 customer routes with an `{organization}` segment tested with another organization's token: all 404 (`TenantIsolationTest`) |
| Customers cannot use staff routes, staff tokens cannot use customer routes | Verified | 416 customer-on-staff checks denied |
| Role integrity (no role holds a permission that does not exist, super-admin is complete) | Verified | `RbacMatrixTest` |
| Function-level access in the web admin UI | Implemented | The UI hides what the API would refuse; the API is the control |

## V5 Validation, sanitization, encoding

| Control | Status | Evidence / gap |
|---|---|---|
| Server-side validation on every write | Implemented | Form requests / inline validators; no automated sweep proves every route validates |
| Mass-assignment protection | Implemented | `$fillable` lists; `HardeningTest` checks `$hidden` on credential-bearing models |
| SQL injection | Implemented | Eloquent and bound parameters throughout; no raw concatenation was found by grep of `DB::raw`/`whereRaw` call sites in the files touched, but no SAST tool was run |
| Output encoding / XSS | Partial | React escapes by default. Markdown rendering is custom (`components/site/Markdown.tsx`) and was not fuzzed. CSP keeps `'unsafe-inline'` for scripts (see V14) so CSP is not a second line of defence against injected inline script |
| SSRF on provider and webhook URLs | Partial | Provider hosts come from admin configuration, not customer input; no allow-list or private-range blocking test exists for admin-entered URLs |
| File upload restrictions | Verified | Phase 14 attachment tests (type, size, scanning hooks) |

## V6 Stored cryptography

| Control | Status | Evidence / gap |
|---|---|---|
| Secrets and provider credentials encrypted at rest | Verified | `HardeningTest` classifies every column in `information_schema` whose name looks secret and requires either an encrypted cast or a hash; 16 encrypted columns asserted |
| Raw card numbers and CVV never stored | Verified | Phase 13 design (hosted payment pages, tokens); `HardeningTest` column classification finds no PAN/CVV columns |
| Key management | Partial | One `APP_KEY` encrypts everything. No key rotation procedure was exercised; the backup plan requires escrow but this was not done in this environment |
| Randomness | Implemented | `random_bytes` / `Str::random` for tokens |

## V7 Error handling and logging

| Control | Status | Evidence / gap |
|---|---|---|
| Audit log for privileged actions, append-only | Verified | `audit_logs` written by staff routes (`staff.activity`); `scripts/ops/dr-drill.sh` restored 500,000 audit rows with equal content fingerprint |
| Secrets not logged | Verified | `SecretRedactorTest`; integration logger tests; this phase's conversion tests assert the GA4 `api_secret` and Meta token never reach `integration_logs`; the network-error path was changed so exception text with the request URL is dropped |
| No stack traces or debug output in production | Verified | Boot guard throws if `APP_DEBUG=true` in production (`AppServiceProvider`); `.env.example` now ships `APP_DEBUG=false` |
| Tamper protection of audit logs outside the database | Not verified | No WORM/off-host log shipping configured |

## V8 Data protection

| Control | Status | Evidence / gap |
|---|---|---|
| Sensitive responses not cached | Verified | `HardeningTest`: non-public responses carry `no-store, private`; only an allow-list of anonymous catalogue endpoints is cacheable |
| Conversion data minimisation | Verified | Hashed identifiers only, consent-gated (`ConversionTrackingTest`) |
| Data retention and deletion | Partial | Documented per module; no automated erasure test |

## V9 Communications

| Control | Status | Evidence / gap |
|---|---|---|
| HSTS, TLS-only | Implemented | Header set in production (`lib/security-headers.ts`, `SecurityHeaders`); TLS termination is not part of this repository and was not tested |
| Origin lock (only the CDN/WAF can reach the origin) | Not verified | Config in `infra/edge`, not applied to any live environment |

## V10 Malicious code

| Control | Status | Evidence / gap |
|---|---|---|
| Secrets in source | Verified | `SecretsInSourceTest` (803 files) and `detect-secrets` baseline: 132 candidates reviewed, all false positives, 0 new |
| Dependency vulnerabilities, JavaScript | Verified | `npm audit`: 0 known vulnerabilities in `apps/web` and the workspace root on 2026-12-24 |
| Dependency vulnerabilities, PHP | **Not verified** | `composer audit` could not run: there is no `composer.lock` in the repository and Packagist is not reachable from the build environment. `scripts/security/scan-dependencies.sh` exits non-zero rather than report clean. Commit a lock file and run it in CI |
| Dependency confusion / supply chain pinning | Partial | `package-lock.json` exists; no signature or provenance verification |

## V11 Business logic

| Control | Status | Evidence / gap |
|---|---|---|
| Paid services never activated from a browser redirect | Verified | Phase 13 tests; the order page reads state from the API |
| Idempotency on money-moving calls | Verified | Phase 07/13 tests |
| Ad conversions sent once per sale, only after payment is confirmed | Verified | `ConversionTrackingTest` |
| Rate limits on checkout, payment, auth, forms | Verified | `HardeningTest` multiplier and limiter tests; limits in `AppServiceProvider` |

## V12 Files and resources

| Control | Status | Evidence / gap |
|---|---|---|
| No public storage route | Verified | `/storage/{path}` served by the local disk was removed (`serve=false`); `RouteSurfaceTest` |
| Dotfiles not served | Implemented | `infra/edge/nginx.conf` (not syntax-checked, nginx not installed here) |

## V13 API and web service

| Control | Status | Evidence / gap |
|---|---|---|
| See `api-security-assessment.md` (OWASP API Top 10 2023) | — | — |

## V14 Configuration

| Control | Status | Evidence / gap |
|---|---|---|
| Security headers on the website | Verified | `e2e/tests/security-headers.spec.ts` (8 tests) and `test/consent-and-headers.test.ts` |
| Security headers on the API | Verified | `HardeningTest` |
| `X-Powered-By` removed | Verified | Both |
| CSP without `'unsafe-inline'` for scripts | **Partial (accepted trade-off)** | Next.js emits inline bootstrap scripts. A nonce-based CSP needs a per-request proxy and makes every page dynamic, which removes static rendering and the CDN caching gains. Recorded as an accepted risk; revisit when the framework supports hash-based CSP for static pages. All other directives are strict (`frame-ancestors 'none'`, `object-src 'none'`, `base-uri 'self'`, `form-action 'self'`) |
| Debug mode and sandbox payments refused in production | Verified | Boot guards; verified by starting the API in production mode with the wrong values |
| Weak revalidation secret refused in production | Verified | `app/api/revalidate/route.ts` |
| Dev secret shipped in earlier zips | **Finding (fixed in tooling)** | `apps/web/.env.local` with a development-only value was included in earlier delivery zips. It is excluded now; treat the value as public and never reuse it |

## Open items that need people or infrastructure

1. Commit `composer.lock`, run `composer audit` in CI (workflow is ready).
2. Apply and test the WAF/rate-limit/origin-lock configuration on a real edge account (`infra/edge`).
3. Independent penetration test, including business-logic abuse and Markdown/XSS fuzzing.
4. Breached-password check, key-rotation drill, off-host immutable audit log.
5. WAL/PITR restore drill on production-sized data (see `disaster-recovery.md`).

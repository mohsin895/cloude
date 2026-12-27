# Security hardening pass (24 Dec 2026)

Requested: high security against attacks, close gaps that allow injection or takeover, and set up Cloudflare. This lists what was **found and fixed**, what was **tested**, and what is **not proven**. It is not a claim that the system is unhackable; no system is, and no penetration test has been done.

## Real gaps found and fixed

| # | Gap | Impact | Fix | Test |
|---|---|---|---|---|
| 1 | `safeNext()` (the post-login "go back to" check) accepted `/<TAB>/evil.example` and similar. Browsers strip tabs and line breaks, turning it into `//evil.example`. | Open redirect after sign-in: phishing from a trusted link. | Rejects control characters and backslashes, parses against a dummy origin and requires the same origin back; length limit. | `apps/web/test/safe-next.test.ts` |
| 2 | nginx **appended** to the visitor's own `X-Forwarded-For`, and the web app takes the first entry as the client address. | A visitor could pick the address the app rate-limits, logs and shows in sign-in history, evading lockouts. | nginx overwrites the header with the real address (restored from `CF-Connecting-IP` only from Cloudflare ranges). | configuration; verify with `infra/edge/verify-edge.sh` |
| 3 | The internal API listener (used by the web server) did not pass the origin secret, so with the origin lock on, every portal request would have been refused with 403. | Outage on launch day when the lock is switched on. | Internal listener adds the secret itself. | compose config validated; **needs a staging run** |
| 4 | Payment redirects from the API were followed blindly. | A broken or hostile gateway reply could send the customer to a non-web address. | `paymentRedirect()` allows only https (or same-site paths). | `safe-next.test.ts` |
| 5 | Production could start with example secrets (`dev-secret`, database password `nelsis`, `http://` URL, log mailer, insecure cookies, demo data). | Known-default credentials in production. | `ProductionGuard` stops the application from serving and `nelsis:preflight` reports it; deploy script runs it first. | `ProductionGuardTest` (14 cases) |
| 6 | Payments, refunds, orders, order items and subscriptions could be deleted (directly or by cascade). | Loss of financial history. | Database delete guards. | `LifecycleTraceTest` |
| 7 | Unknown host names and bare-IP requests received the site certificate. | Easier discovery of the origin. | Default server refuses the TLS handshake. | configuration only |

## Attack-payload sweep (new, automated)

`apps/api/tests/Feature/Security/AttackPayloadTest.php` calls **every** API route (280 GET, 414 write routes as the most privileged staff role, and 190+ portal routes of a real organisation) with SQL-injection strings, script tags, CRLF header injection, cloud-metadata URLs, path traversal, oversized values, NoSQL-style operators and privileged fields (`is_admin`, `role`, `permissions`). Every route must answer without a 5xx, without database errors or stack traces, and without injecting headers or cookies. It passes. A mass-assignment test confirms that profile routes ignore `is_admin`, `role` and similar fields. New routes are covered automatically.

Limits of this evidence: most probes use made-up identifiers and are stopped by authorisation or validation before deep code runs (about a third reach business logic with a 200 or 422); it finds crashes and leaks, not logic flaws; it does not replace a penetration test.

## What already protected the application (re-checked in this pass)

- Database access uses bound parameters; the few raw SQL fragments are built from server-side definitions, never from request input.
- No shell execution, `eval` or `unserialize` in application code; server-side request URLs are checked by `UrlGuard` (private and metadata addresses refused); uploads are validated and served as attachments.
- `dangerouslySetInnerHTML` is used only for escaped JSON-LD (`<` escaped), the theme bootstrap script and generated QR images; mass assignment is explicit (`$fillable`).
- Content-Security-Policy, framing, referrer and permissions headers on web and API; cookies are `HttpOnly`, `Secure`, `SameSite=Lax`; cross-site chat posts are refused.
- Sign-in lockout, per-route rate limits, mandatory staff MFA in production, encrypted provider credentials, append-only audit and ledger.

## Not done / not proven

- No external penetration test; no authenticated scanner (ZAP) run; no fuzzing of the provider adapters against real services.
- The CSP still allows inline scripts (Next.js bootstrap); a nonce policy is future work.
- PHP dependencies are unaudited (no `composer.lock`, registry unreachable here): run `composer update && composer audit` first.
- Cloudflare and the nginx changes have not run against a real account or container (see `docs/cloudflare/CLOUDFLARE-SETUP.md`).

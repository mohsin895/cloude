# Phase 17: Third-party integrations and developer platform

## What exists

**Integration center (staff, `/admin/integrations`)** — permissions `integrations.view`, `integrations.manage`, `developer.view`.

| Area | What it does |
|---|---|
| Provider directory | 49 providers in 18 categories (payment, cloud, hosting panels, registrars, DNS, email, SMS, WhatsApp, live chat, CDN, monitoring, backup, security, AI, analytics, advertising, CRM, accounting). Each definition holds auth scheme, credential fields, base URL, API versions (current / preview / deprecated / retired), a health-check request and capability probes. Custom providers can be added. |
| Connections | One row per credential set, sandbox or production. Credentials are encrypted with Laravel's `encrypted:array` cast, accepted write-only, and returned only as "set / not set". Blank on edit keeps the stored value. |
| Connection testing | Sends the provider's health request through `UrlGuard` (https only, no private/loopback/metadata addresses, no redirects) and records latency and result. "Detect capabilities" runs the provider's read-only probes. |
| Enable / disable | A production connection can be enabled only after a successful test made after the last credential change. Changing credentials, version, address or environment voids the test and switches production off. |
| Health monitoring | `nelsis:integrations:check` runs every few minutes (setting `integrations.health_interval_minutes`). Three failures in a row → *down* and an alert; recovery closes it. History and uptime on the connection page. |
| Logs | Tests, checks, inbound webhooks and errors. Every context passes `SecretRedactor` (keys, tokens, card numbers, authorization headers, URL userinfo and query secrets) before it is written. Pruned by `nelsis:integrations:prune`. |
| Alerts | Opened on down / recovered / endpoint disabled; acknowledge and resolve in the console; staff with the permission are notified. |
| Webhooks | Event catalog (`order.*`, `invoice.issued/paid/void`, `ticket.created`, `webhook.test`). Platform endpoints (all organisations) and customer endpoints. Deliveries are signed `Nelsis-Signature: t=…,v1=hmac_sha256(secret, "t.body")`, retried with growing delays, and an endpoint is switched off after repeated failures. Retry queue: retry now or abandon. |
| Inbound receivers | Generic `POST /api/v1/integrations/inbound/{token}` per connection: verifies `X-Nelsis-Signature: sha256=…` (HMAC of the raw body) and logs. It triggers nothing. Native receivers (payment, hosting, domain, email) stay with their own modules and are listed. |

Providers whose credentials already live in a native module (payment gateways, AI providers, hosting panels, compute providers) are **linked, not duplicated**: the directory shows their status read-only and links to the owning module.

**Developer portal (customer, `/account/developer`)** — owners and administrators (`api_tokens.manage`).

- **API reference** generated from the live route table (customer endpoints only), with scopes, rate limits and errors.
- **Code examples** in curl, JavaScript, PHP and Python, plus webhook signature verification.
- **API keys** (`/account/api`): scoped to the creator's own permissions (never member, ownership or key management), live or sandbox, per-key rate limit, optional IP / CIDR allow-list, expiry.
- **Sandbox**: `/api/v1/sandbox/organizations/{org}/…` returns fixed sample data and changes nothing. Sandbox keys (`ncl_sbx_`) work only there; live keys never do.
- **OAuth 2**: authorization code with mandatory PKCE (S256), refresh-token rotation with replay detection (replaying a used code or refresh token revokes the whole grant), RFC 7009 revocation, exact redirect-URI matching. Access tokens are ordinary scoped tokens (`ncl_oat_`).
- **Webhook management**, **usage analytics** and **request logs** (route template, status, duration, caller address; never bodies, query strings, headers or tokens).

## Security properties (each covered by a test)

- Credentials never appear in any API response, log row, alert, outbox event or audit entry.
- Outbound requests cannot reach private networks, loopback, link-local or metadata addresses, and do not follow redirects.
- Webhook signing secrets and OAuth client secrets are shown once when created or rotated. OAuth codes and refresh tokens are stored as SHA-256 hashes.
- Sandbox and live keys cannot cross over. Rate limiting returns 429 with `Retry-After`.
- A key can never hold a permission its creator lacks or one that manages people, ownership or keys.

## Operating it

```bash
cd apps/api
php artisan migrate
php artisan db:seed --class=IntegrationCatalogSeeder   # re-run to pick up directory changes; it does not overwrite staff edits to enabled state
php artisan schedule:work                              # health checks, webhook delivery, pruning
php artisan queue:work
```

Settings (`/admin/system` → Integrations & developer platform): health interval (5 min), failures before down (3), log retention (30 days), alert recipients, webhook attempts (6), webhook timeout (8 s), endpoint disable threshold (10), default and maximum API rate limit (60 and 600 per minute), API log retention, sandbox on/off, OAuth on/off.

## Honest limits

- The directory definitions (health paths, auth schemes, versions) were written from public documentation and **have not been verified against live provider accounts**; nothing outside the sandbox could be contacted during development, so provider calls are tested with mocked HTTP. Test each connection and correct the definition in the console if a provider answers differently.
- Categories without a consuming feature (for example analytics or advertising) only store, test and monitor credentials; nothing in the platform reads them yet.
- Inbound generic webhooks verify only the generic HMAC; provider-specific signature schemes are not implemented there.
- Webhook events are limited to the catalog above. Delivery can lag by up to about two minutes (outbox relay, then delivery, each minutely).
- OAuth supports authorization code + PKCE and refresh only (no client credentials). The sandbox has a small fixture set and sends no webhooks.
- OAuth-only providers such as Xero and QuickBooks are not in the directory.

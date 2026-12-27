# Customer portal (Phase 05)

The control panel at `/account` in the Next.js app. Every figure on it comes from the Laravel API; nothing is hard-coded.

## How a request flows

Browser → Next.js server component or server action → `GET/POST /api/v1/organizations/{org}/…` with the customer's bearer token (held in the httpOnly `ncl_session` cookie, never sent to the browser) → Laravel → PostgreSQL.

The active organisation is kept in the `ncl_org` cookie (switcher at the top of the sidebar). It only selects a context: the API checks membership and role on every call, so a forged cookie cannot widen access.

## Authorisation

Three checks on every portal endpoint:

1. `auth:sanctum` and `actor:customer`. Staff tokens are refused.
2. `org.member`: the caller must belong to `{organization}`. A non-member gets 404, so the API does not reveal whether the organisation exists. An organisation API token works only for its own organisation (403 `auth.token_scope`).
3. A role permission in the controller (`services.view`, `services.manage`, `domains.manage`, `billing.view`, `billing.manage`, `support.view`, `support.manage`). API tokens are further limited to their scopes.

Every query is filtered by `organization_id`. A resource id from another organisation returns 404, and a `service_id` from another organisation is rejected when attaching it to a ticket. The dashboard leaves out (sets to `null`) any section the role may not see, so a technical member never receives billing figures.

Pest tests in `apps/api/tests/Feature/Portal` cover this: cross-organisation 404s for every resource, role matrices, token scopes and staff refusal.

| Role | Services, domains, DNS, email | Change services / DNS | Billing | Change billing | Tickets |
|---|---|---|---|---|---|
| Owner, Administrator | ✓ | ✓ | ✓ | ✓ | ✓ |
| Technical | ✓ | ✓ | – | – | ✓ |
| Billing | – | – | ✓ | ✓ | ✓ |

## Sections

| # | Section | Route | API |
|---|---|---|---|
| 1 | Overview | `/account` | `dashboard`, `billing/spending` |
| 2 | My services | `/account/services` | `services` |
| 3–7 | Hosting, VPS, VDS, GPU, Dedicated | `/account/services/{type}`, `/account/service/{id}` | `services?type=`, `services/{id}`, `usage`, `actions`, `cancellation` |
| 8 | Domain portfolio | `/account/domains`, `/account/domains/{id}` | `domains` |
| 9 | Business email | `/account/email` | `email/domains`, `…/mailboxes` |
| 10 | DNS management | `/account/dns`, `/account/dns/{zone}` | `dns/zones`, `…/records` |
| 11 | SSL | `/account/ssl` | `services?type=ssl` |
| 12 | Backups | `/account/backups` | `services?type=backup` |
| 13 | Billing | `/account/billing` | `billing/summary`, `billing/spending` |
| 14 | Invoices | `/account/billing/invoices`, `/{id}` (printable) | `billing/invoices` |
| 15 | Payments | `/account/billing/payments` | `billing/payments` |
| 16 | Wallet | `/account/billing/wallet` | `billing/wallet` (ledger entries) |
| 17 | Subscriptions | `/account/billing/subscriptions` | `billing/subscriptions` |
| 18 | Support | `/account/support`, `/new`, `/{id}` | `support/*` |
| 19 | Team | `/account/team` → organisation page | `organizations/{id}/members`, `invitations` |
| 20 | API | `/account/api` | `organizations/{id}/api-tokens` |
| 21 | Security center | `/account/security`, `/sessions`, `/activity` | `auth/*` |
| 22 | Profile settings | `/account/profile` | `auth/me` |

Plus Notifications at `/account/notifications`, with an unread badge on the bell.

## List conventions

* `?search=`, filters, `?sort=field` or `?sort=-field` (only listed fields; any other field returns 422), `?page=`, `?per_page=` (at most 100).
* `?format=csv` streams the filtered list (up to 10,000 rows) with a UTF-8 BOM. Cells that start with `= + - @` are prefixed with `'` so spreadsheets do not run them as formulas.
* In the web app, filters are GET forms and sort headers are links, so they work without JavaScript. "Export CSV" goes through `/account/export`, which proxies only an allow-listed set of lists using the session cookie.

## What is real and what waits for integrations

| Feature | State |
|---|---|
| Power start, stop and reboot | Queued as a `provisioning_jobs` row (`action=power`) with an audit entry. A second request while one is pending returns 409. With the manual provider, the operations team carries it out. The portal says so and does not claim the server rebooted. |
| Cancellation | Real. It sets `cancel_requested_at`, turns off auto-renew and ends the subscription at the close of the paid period. It can be withdrawn. A reason is required for the record. |
| DNS records | Stored with full validation (record formats; no CNAME at the apex or beside other records; MX/SRV priority; no duplicates; at least two apex NS records) and audited. Zones show as **pending** until a DNS provider publishes them. |
| Domain auto-renew | Real. Lock, privacy and name-server changes return 409 `domain.registrar_unavailable` while `REGISTRAR_DRIVER=null`, and the portal tells the customer to open a ticket. |
| Mailboxes | Listed. Creating or deleting mailboxes waits for the mail platform integration. |
| Online payment, wallet top-up | Not offered: no payment gateway is enabled. Invoices explain bank transfer instead. Payments count only once verified (`verified_at`). |
| Usage charts | Read from `usage_samples`. They stay empty until a provider or agent reports readings. |

## Charts

Charts are SVG with design-system tokens: monthly spending as bars, usage as a line with an area fill. Each has a hover and keyboard tooltip, an accessible summary, and a "Show table" view with the same numbers. Each chart has one series and one value axis.

## Demo data

`php artisan nelsis:demo-customer email@example.com [--password=]` works only when `APP_ENV` is `local` or `testing`. Its records are labelled demo: the "(demo)" billing entity with prefix `DEMO`, a disabled "Recorded by staff (demo)" gateway, documentation IP ranges (RFC 5737 and RFC 3849), and `T-DEMO-` ticket numbers. The Pest and Playwright suites use the same builder (`database/seeders/Demo/DemoCustomerBuilder.php`).

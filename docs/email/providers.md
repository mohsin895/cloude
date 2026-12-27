# Business email: providers, architecture and what is verified

Phase 12 separates two things that are often confused:

| Family | Purpose | Provider type | Built adapters |
|---|---|---|---|
| **Mailbox hosting** | Customers' own mailboxes (IMAP/POP3/SMTP submission, webmail, spam filtering) | `mailbox_hosting` | Mailcow |
| **Transactional delivery** | Mail the platform itself sends (invoices, resets, alerts) | `transactional_email` | Postmark, generic SMTP relay |

They have separate interfaces (`MailboxProviderAdapter`, `TransactionalAdapter`), factories, staff screens and credentials. A transactional
provider can never host a mailbox and a mailbox platform is never used to send platform mail.

## Provider evaluation

| Platform | Family | Decision | Why |
|---|---|---|---|
| Mailcow (dockerised) | Mailbox | **Built** | Self-hosted, full REST API (domains, mailboxes, DKIM, quotas, sync jobs, spam policy, quarantine, queue), no per-seat licence |
| Postmark | Transactional | **Built** | Server and account API, domains with DKIM and Return-Path, bounce/complaint webhooks |
| SMTP relay (any) | Transactional | **Built** | Universal fallback (SES SMTP, SendGrid SMTP, Mailgun SMTP, own relay) |
| Google Workspace, Microsoft 365 | Mailbox | Evaluated, not built | Resale and licensing rules differ per programme; needs partner agreements |
| Zimbra, Open-Xchange, Stalwart, Titan | Mailbox | Evaluated, not built | The adapter interface fits; each needs its own contract check |
| cPanel mail | Mailbox | Evaluated, not built | Already reachable through the Phase 9 hosting adapters |
| Amazon SES, SendGrid, Mailgun (HTTP APIs) | Transactional | Evaluated, not built | Reachable today through the SMTP relay adapter |

## Safety rules that are enforced in code

- A domain is DNS-verified before anything is created at the platform. Ownership is never assumed.
- Customers choose their own mailbox passwords. The server never generates, returns, logs or stores one. Passwords wait, sealed, inside
  the queued operation and are wiped when it ends.
- An ambiguous result (timeout after a create or delete) is never re-sent. It is read back from the platform and, if still unclear, left
  in `needs_review` for staff.
- A change shows as done only after the platform's own read-back confirms it. Provider credentials are write-only.
- Provider webhooks are monitoring hints only, behind an unguessable per-account URL.
- Transactional sending skips suppressed addresses (hard bounces, complaints, manual).
- Package limits (mailboxes, domains, storage pool, largest mailbox) are checked on the server.

## Verified against official documentation

Mailcow: API key in `X-API-Key`, HTTP 200 with a `[{type: success|danger|error, msg}]` body, endpoints `add/edit/delete/get` for domain,
mailbox, dkim. Postmark: server and account tokens, `/email`, `/domains`, no HMAC on webhooks.

## NOT verified. Check these before going live

- **None of the adapters has been run against a live Mailcow, Postmark or SMTP server.** They are tested against fakes only
  (Pest with faked HTTP/SMTP, and the Playwright journey with `e2e/fake-mailcow`, which proves our request contract, not the real product).
- Mailcow: quota units (assumed bytes on read, MB on write), the `{}` answer for a missing object, `mailq` field names, the
  sync job add response and listing, and the spam policy listing shape.
- Postmark: per-event webhook field names.

## Known limits

- Suspending a service does not yet suspend its mailboxes (the provisioning interface only has `create`).
- No add-on purchase for extra mailboxes. No server-side IMAP login test before a migration.
- Anti-phishing is the platform's Rspamd engine, our stricter reject threshold, block/allow lists and the held-mail view. Customers cannot
  release or delete held mail.
- The DNS check for e2e reads a file (`EMAIL_DNS_FIXTURE`); it is refused in production.

## Operating it

- `php artisan nelsis:email:dispatch` runs every minute and `nelsis:email:sync` every 15 minutes (see `routes/console.php`).
- Staff console: `/admin/email`. Customer: `/account/email`. API: `docs/api/backend.openapi.json`.

# Support centre, live chat, notifications and status (Phase 14)

## What exists

| Area | Where | Notes |
|---|---|---|
| Tickets | Customer: Account → Support. Staff: Admin → Support tickets | Departments, categories, priority, assignment, internal notes, attachments, status, SLA, escalation, history, satisfaction survey. |
| Live chat | Widget on every public and account page. Staff: Admin → Live chat | Agent assignment, transfer between departments, conversation history, file attachments, customer identity (signed-in or unverified visitor), offline form. |
| Notifications | Customer: Account → Notifications. Staff: Admin → Notifications | Email, in-app, SMS, push, WhatsApp, with per-topic preferences, a delivery log and editable templates. |
| Knowledge base | Public: `/knowledge-base`. Staff: Admin → Knowledge base | Guides, troubleshooting guides, FAQ, full-text search, "was this helpful" votes. |
| Status page | Public: `/status`. Staff: Admin → Service status | Staff-declared incidents and maintenance, history, email subscribers (double opt-in). |

## What is **not** what it may look like

- **Chat uses short polling, not WebSockets.** An open widget asks for new messages about every 3 seconds (only while the tab is visible); the agent console polls the same way. That is simple and robust behind any proxy, but it is not instant and it costs a request per open chat every few seconds (limit 240/min per client). A WebSocket/Reverb transport can be added later behind the same `seq` cursor without changing storage.
- **The status page is not a health check.** Components show "No incident reported" unless staff declared an incident or maintenance window. The API says so in its response and the page repeats it.
- **SMS, push and WhatsApp adapters were written from the providers' public documentation and tested only against fakes.** No Twilio, FCM or WhatsApp Cloud API account exists in this environment, so no real message has been sent. Test each with sandbox or test credentials before relying on it (Admin → Notifications shows each channel as Ready or Not configured).
- **ClamAV integration is untested live.** Built-in checks always run (below); malware scanning only happens if `CLAMD_HOST` points at a daemon.
- **There is no inbound email-to-ticket.** Guest tickets (from the offline form) are answered by email, but a reply to that email does not reach the ticket. Customers with an account reply in the portal.
- **SLA clocks run around the clock** (no business hours or holidays), and **no SLA targets are seeded.** A priority with no target has no deadline and never breaches. Set all four under Support → Departments, SLA & rules.
- **Invoice reminders by email stay with the billing engine (Phase 8).** Phase 14 adds the other channels and the lifecycle scan for expiry, renewal, provisioning, payment and security events.

## Tickets

**Statuses:** open, awaiting_staff, awaiting_customer, on_hold, resolved, closed. A customer reply reopens a resolved ticket and sets awaiting_staff; a staff reply sets awaiting_customer. Resolved tickets close automatically after `support.sla.resolved_auto_close_days` (5) and a survey link goes out (valid `survey_days`, 14).

**SLA:** each priority has a first-reply and a resolution target in minutes. The clock pauses in `awaiting_customer` and `on_hold`, and the paused time is added back to the due times on resume. `nelsis:support:sweep` (every minute) marks breaches.

**Escalation:** level 1 is raised automatically on a first-reply breach (department leads are notified), level 2 on a resolution breach (priority raised to at least high, managers notified), level 3 is manual (priority urgent). A manual escalation can only go up (409 `ticket.already_escalated` otherwise). Each step is in the ticket history.

**Visibility:** staff-only events and internal notes never appear in the customer API. Customers see a limited set of event fields.

**Permissions:** `support.view` read, `support.reply` reply/assign/escalate/spam, `support.manage` departments, categories, SLA, canned replies and spam rules, `chat.agent` the chat console, `status.manage` incidents, `cms.manage` knowledge base, `notifications.manage` channel status, delivery log and templates. Within an organisation, `support.view` reads tickets and `support.manage` opens, replies and rates.

## Attachments (tickets and chat)

Every upload is treated as hostile.

1. **Extension allow-list** (`png jpg jpeg webp pdf txt log csv json zip`), max 10 MB each, 5 per ticket message (3 per chat message), 50 MB per sender per day.
2. **Real type is read from the bytes**, not from the name or the browser's Content-Type. A mismatch is refused.
3. **Executables and scripts are refused** by signature (PE, ELF, Mach-O, shebang scripts, HTML/SVG and similar) whatever the extension.
4. **Images are decoded and re-encoded** with GD, which removes metadata and anything appended after the image.
5. **PDFs** with active content tokens (JavaScript, launch actions, embedded files, auto-open) are refused. This is a byte scan, not a PDF parser.
6. **Zip files** are inspected without extraction: encrypted entries, path traversal, executables inside, nested archives and decompression-bomb ratios are refused.
7. **Optional ClamAV** (`CLAMD_HOST`, `CLAMD_PORT`): the file is streamed to clamd (INSTREAM). If the daemon cannot be reached the file stays `pending` and cannot be downloaded; `SUPPORT_REQUIRE_SCAN=true` makes a configured scan mandatory.
8. **Storage:** random names on the private disk (never web-served), the original name only as metadata.
9. **Download:** only through the API after an authorisation check; `Content-Disposition: attachment`, `X-Content-Type-Options: nosniff`, a sandboxing CSP. Files that are not `clean` cannot be downloaded.
10. Every attachment must belong to a ticket message or chat message (database check), so there are no orphan files.

## Anti-spam

Applies to guest forms, tickets and chat. Score: flag at 4 (the ticket is held out of the queue, staff are not alerted, the sender gets a normal reply), reject at 8. For chat any non-ok verdict is refused.

- Honeypot field (`website`), rejected with a neutral message.
- Signed, single-use form token (HMAC, expires after 1 hour, must be at least 3 seconds old). Guest clients fetch it from `GET /support/options`.
- Link counts and URL shorteners, shouting, repeated text (texts of 80+ characters only, so repeated greetings are fine), throwaway email domains.
- Staff rules (text, email, domain, weight 1–10) under Support → Departments, SLA & rules.
- Rate limits per IP, per email and per signed-in user.
- Held tickets are listed under "Held as spam" and can be released with one click.

## Notifications

`Notifier::send($recipient, $topic, $context)` is the only entry point. It applies the recipient's preferences, creates one `notification_deliveries` row per channel and hands it to the channel driver.

- **Never "sent" without proof:** a channel that is not configured records `skipped` with the reason; a provider error records `failed` with the provider's message; `sent` means the provider accepted the message.
- **Mandatory channels** (account security and billing on email and in-app) cannot be switched off.
- **De-duplication:** a unique key per topic, subject and channel, so scans and retries never double-send.
- **WhatsApp** needs a confirmed opt-in on a phone verified by code in the customer's profile, and an **approved template** (enter its name and approval status under Admin → Notifications → Templates). Free-text WhatsApp messages are never sent.
- **Push** devices are listed per customer. Registering a browser or phone needs a client with the Firebase SDK; this repository has the API (`POST /auth/push-devices`) and the FCM sender, not a mobile app or web-push client.
- **Automatic notifications** (topic → trigger): service expiry and renewal reminders, payment received/failed, provisioning complete/failed, security alerts (new device, password and MFA changes, lockout), ticket events, status updates. Billing events fire from model observers; expiry and overdue state changes made by bulk updates are picked up by `nelsis:notifications:scan` (hourly).

### Configuration (`.env`)

```
SMS_DRIVER=none|twilio|log      TWILIO_SID= TWILIO_AUTH_TOKEN= TWILIO_FROM= (or TWILIO_MESSAGING_SERVICE_SID=)
PUSH_DRIVER=none|fcm|log        FCM_PROJECT_ID= FCM_CLIENT_EMAIL= FCM_PRIVATE_KEY=
WHATSAPP_DRIVER=none|cloud|log  WHATSAPP_PHONE_NUMBER_ID= WHATSAPP_ACCESS_TOKEN= WHATSAPP_APP_SECRET= WHATSAPP_VERIFY_TOKEN=
CLAMD_HOST= CLAMD_PORT=3310     SUPPORT_REQUIRE_SCAN=false
```

The `log` drivers only work in local and testing environments. Use sandbox/test credentials first; moving to production needs real credentials and a real test message to a number you control.

WhatsApp webhooks: `GET/POST /api/v1/webhooks/whatsapp` (the POST verifies `X-Hub-Signature-256` with the app secret).

## Knowledge base and FAQ

`/knowledge-base` lists categories and guides, with a troubleshooting label, a search box (PostgreSQL full-text search, `websearch_to_tsquery`) and a type filter. Each article records views and one changeable helpful/not-helpful vote per visitor (stored as a salted hash, never the IP). Content is edited under Admin → Knowledge base (draft/published) and every change is audit-logged. Demo troubleshooting guides and an FAQ are seeded **only in local development** and are labelled as demo content.

## Status page and incidents

Staff create an incident (investigating → identified → monitoring → resolved) or a maintenance window (scheduled → in_progress → completed), choose affected components and their effect, and post public updates. `nelsis:status:announce` emails confirmed subscribers once when an item is published and once when it is resolved. Subscribing is double opt-in (a confirmation email with a button page, so mail scanners that prefetch links cannot confirm), and every email carries a signed unsubscribe link. The subscribe form returns the same answer for any address so it cannot be used to find out who subscribed.

## API summary

Public (site key): `GET support/options`, `POST support/messages`, `POST support/chat`, `GET|POST support/chat/{id}[...]` (header `X-Chat-Token`), `GET|POST support/survey/{token}`, `GET public/status`, `GET public/status/history`, `GET public/status/incidents/{id}`, `POST public/status/subscribers[...]`, `GET public/kb/search`, `POST public/kb/articles/{slug}/vote`.
Customer: `organizations/{org}/support/*`, `auth/notification-preferences`, `auth/push-devices`, `auth/whatsapp`.
Staff: `staff/support/*`, `staff/chat/*`, `staff/status`, `staff/knowledge/*`, `staff/notifications/*`. See `docs/api/backend.openapi.json`.

The chat token never reaches page scripts: the Next.js app keeps it in an httpOnly cookie and forwards it from its own `/api/support/chat/*` routes.

## Running it

```
php artisan nelsis:support:sweep        # every minute: SLA breaches, chat timeouts, pending scans
php artisan nelsis:status:announce      # every minute: subscriber emails
php artisan nelsis:notifications:scan   # hourly: expiry, renewal, overdue and similar
php artisan db:seed --class=SupportReferenceSeeder   # ticket categories and status components (no SLA targets)
cd apps/api && vendor/bin/pest tests/Feature/Support tests/Feature/Notifications tests/Feature/Status
PGPASSWORD=nelsis DB_HOST=127.0.0.1 bash e2e/run.sh tests/support.spec.ts
```

## Verification (Phase 14)

- Pest: Support, SpamGuard, Notifications, Status/KB suites, plus the full-suite migration rollback test (every Phase 14 migration now has a complete `down()`).
- Larastan level clean; Pint clean; `tsc` and `next build` clean.
- Playwright `e2e/tests/support.spec.ts`: a customer opens a ticket with an attachment, staff reply and add an internal note (hidden from the customer); a visitor chats with an agent through the real widget and console; the public knowledge base and status page render. Full e2e suite: all other journeys still pass.
- Agent console requests go to `/admin/chat-api/*` (not `/api/*`) because the staff session cookie is scoped to `/admin`.

# NELSIS CLOUD: Administrator manual

For staff who run the platform through the admin console (`/admin`). Every action is permission-checked and written to the **Activity log**. Menu names below match the console.

## 1. Signing in

1. Go to `/admin/login`. Enter work e-mail and password, then the six-digit code from your authenticator app. New staff must enrol two-factor authentication before anything else opens; recovery codes are shown once, store them safely.
2. After repeated wrong passwords the account locks for 15 minutes, doubling on repeats. A super-admin can see lockouts in **Security center**.
3. Sessions end after 60 minutes idle. **My security** lists your sessions and lets you end the others.

## 2. Roles and access

**Staff** creates accounts; **Roles & permissions** assigns permissions. Principle: give each person only what their job needs (support agents do not see finance; billing cannot change integrations). Sensitive actions need a second person ("four-eyes"): refunds, some price changes and role changes appear in **Approvals** for another authorised staff member. You cannot approve your own request. Staff MFA cannot be turned off by staff; resets need a second administrator.

## 3. Daily work

| Task | Where |
|---|---|
| What needs attention today | **Overview** (KPIs), **Approvals**, **Provisioning queue**, **Support tickets**, **Payments** (problems first) |
| Look up a customer, their services, invoices, tickets | **Customers (CRM)** |
| Orders: see, search, cancel unpaid, view history | **Orders** |
| Failed or stuck activation | **Provisioning queue** → open the row → read the provider answer → fix cause → **Retry** |
| Invoices, credit notes, wallet, revenue, reconciliation, accounting export | **Finance**, **Reports** (CSV exports are audited) |
| Manual (bank) payments | **Payments** → find the customer's report → compare with the bank statement → confirm. Never confirm without the statement. |
| Refunds | **Payments** → payment → Refund → a second staff member approves under **Approvals**. The refund is sent to the provider and stays "processing" until the provider confirms. |
| Suspend / reinstate | Automatic from billing (overdue after the grace period) and on payment. Manual suspend requires a reason. Services are suspended at the provider, and shown suspended only when the provider confirms. |
| Cancellation | Customers schedule cancellation at the end of the paid period; staff see it on the service. |

## 4. Catalogue and prices

**Catalog & pricing**: products, plans, cycles, regions, attributes, promotions. Prices are decimal values with a currency; never type a rounded figure from a spreadsheet. A promotion that starts at the same time as a regular price wins. Quote-only plans produce **Quote requests**; staff answer from there, or create a **Custom quotation** that the customer can accept (accepted quotes are invoiced once).

## 5. Providers

Everything external is configured in **Integration center**: payment gateways, domain registrars, hosting panels, Proxmox, mailbox platform, e-mail/SMS/WhatsApp, maps, analytics. Rules:

1. Enter credentials, press **Test connection**. Credentials are stored encrypted and never shown again, only "set".
2. Payment gateways start in **sandbox**. Moving to live needs live credentials, a passing connection test and an explicit switch; the console will not make a gateway live from a sandbox test.
3. Watch **Provider directory** health and **Webhooks & retry queue**. Failed deliveries retry automatically with back-off; you can retry by hand.
4. Rotate a leaked credential by disabling the connection first, then replacing the secret.

## 6. Support and communication

**Support tickets** (SLA clocks, departments, internal notes hidden from customers, escalation), **Live chat** (agents take, transfer chats; offline form becomes a ticket), **Knowledge base**, **Service status** (post incidents; customers see them on the public status page), **Notifications** (templates, e-mail/SMS/in-app, delivery log).

## 7. AI copilot

Assists with drafting replies, summarising tickets, triage proposals and insights. **It cannot do anything on its own**: it has no direct access to infrastructure, cannot refund, change payment details or alter permissions. Every proposal that would change something appears as a draft that a person must approve, with the same permission checks as the manual action. Configure the model in **AI copilot → Configuration**; without a configured model the assistant says it is unavailable.

## 8. System

**System settings** (validated, resettable to default, changes audited), **Feature flags**, **Security center** (logins, blocks, MFA coverage), **Activity log** (who did what, when, from where). Marketing tools (**Campaigns, Leads, Affiliates, Pages, Blog posts, Redirects**) live in the same menu.

## 9. Rules of thumb

* Never ask a customer for a password or card number. The console never shows either.
* Never mark something paid, registered or provisioned because a customer says so; the provider's confirmation is the source of truth.
* If something looks like an incident, stop and follow `docs/operations/incident-response-guide.md`.

# Acceptance matrix: Phase 19 flows

Each flow lists the automated tests that exercise it. "Pest" = backend suite (`apps/api/tests`, real PostgreSQL and Redis, providers replaced by fakes with HTTP fakes). "PW" = Playwright in Chrome through the real Next.js app, Laravel API, PostgreSQL and Redis, with local fake provider servers (`e2e/fake-*`). **Passing means passing against fakes and sandboxes; no live provider was called.**

| # | Flow | Pest | Playwright |
|---|---|---|---|
| 1 | Customer registration | Identity/RegistrationAndVerificationTest | customer-auth: register, verify email, sign out and back in; validation errors next to fields |
| 2 | Login (incl. lockout, sessions, new-device alert) | Identity/LoginAndLockoutTest, SessionsAndDevicesTest | customer-auth: lockout, sessions, sign-in history |
| 3 | MFA (enrol, recovery codes, trusted device, staff enforcement) | Identity/MfaTest, Admin/StaffAuthTest | customer-auth: two-factor flow; admin: staff must enrol before console |
| 4 | Password recovery | Identity/PasswordTest | customer-auth: recovery by email link; change password keeps current session only |
| 5 | Product selection (search, compare, recommend) | Catalog suite (Feature/Catalog) | catalog: search, compare, recommend from catalog data |
| 6 | Package configuration (price from engine) | Catalog pricing tests | catalog: wizard re-prices every change |
| 7 | Checkout | Orders/CartAndCheckoutTest (one order for duplicate/concurrent requests, capacity hold) | checkout: guest cart to active order |
| 8 | Payment success | Orders/PaymentVerificationTest, Payments/* | checkout: verified payment, provisioning, activation |
| 9 | Payment failure | Payments/GatewayLifecycleTest, ProviderAdaptersTest (declined, cancelled, mismatching answers) | checkout: declined payment leaves order open and a retry pays it |
| 10 | Duplicate payment callbacks | Payments/ProviderAdaptersTest (replay changes nothing), Orders/PaymentVerificationTest (ignores replayed and forged notifications) | covered at API level; not a browser flow |
| 11 | Invoice generation (numbering, PDF) | Billing/InvoiceEngineTest | billing: staff invoice, pay from balance, download PDFs; portal invoices |
| 12 | Recurring billing (renewal invoice once, usage, dunning) | Billing/SubscriptionBillingTest | billing: plan change preview; (no browser flow for the scheduler run) |
| 13 | Refund (four-eyes, provider refund idempotency) | Orders/FulfilmentAndAdminTest (two-person refund), Billing/InvoiceEngineTest (four-eyes invoice refund), Payments/GatewayLifecycleTest (Stripe refund, idempotency key, lost-answer hold) | payments: sandbox payment visible to staff |
| 14 | Domain registration | Domains/RegistrarFlowTest | domains: registrar setup, register, manage |
| 15 | Domain renewal | Domains/RegistrarFlowTest (paid renewal order, expiry only from registrar), Billing/SubscriptionBillingTest (renewal invoice raised once) | **domains: renewal added in Phase 19** (renewal order, payment, registrar-confirmed Renew operation) |
| 16 | Hosting provisioning | Hosting/ProvisioningTest | hosting: server setup, automated provisioning, dashboard |
| 17 | VPS provisioning | Compute/ProvisioningTest | compute: Proxmox setup, order, provision, manage |
| 18 | GPU ordering and allocation | Compute/GpuTest (never the same device to two servers; multi-GPU on one node; maintenance skipped; hourly billing) | compute: staff "Servers & GPUs" console only; **no browser GPU order** |
| 19 | Email account creation | Email/MailboxLifecycleTest, ProvisioningTest | email: platform setup, order, verify domain, manage mailbox |
| 20 | Suspension and reinstatement | Billing/SubscriptionBillingTest (grace, suspend, reinstate on payment), Compute/ProvisioningTest, Hosting, Email/MailboxLifecycleTest | hosting, email specs |
| 21 | Cancellation (end of period, unpaid orders) | Orders/FulfilmentAndAdminTest (cancel unpaid), Portal/PortalActionsTest (end-of-period cancellation, withdraw) | portal: cancel and keep |
| 22 | Support tickets (attachments, SLA, live chat) | Support/* | support: ticket with attachment; live chat; knowledge base and status |
| 23 | Notifications | Notifications/NotificationCentreTest, Identity/NotificationsTest (security notifications) | payments: notification for staff; customer history |
| 24 | Admin workflows (staff, roles, settings, reports, approvals, quotations) | Admin/*, Management/* | admin, management specs |
| 25 | Provider failure recovery (retry, back-off, gateway health, refusal then retry) | Hosting/Compute/Domains/Email ProvisioningTest, Payments/GatewayLifecycleTest, Integrations suite | integrations: provider health, retry queue |
| 26 | AI permission boundaries | Ai/ApprovalTest, AssistantTest, StaffAiTest | ai: drafted ticket only after confirmation; triage proposal changes nothing until approved |

## Known gaps in this matrix

* Flow 10 and 12 have no browser test (they are server-side by nature: callbacks and the scheduler).
* Flow 18: GPU ordering through the browser is not covered; allocation and billing are covered in Pest.
* No test calls a live provider. Provider adapters are checked against fakes written from the providers' published API contracts.

# Integration inventory

Status words: **Verified against fake** = the adapter passes tests against a fake server written from the provider's published API contract. **Not live-tested** = no real account, real money or real machine was used. Nothing here has been run against a real provider.

## Payment gateways (`apps/api/app/Modules/Payments`)

| Provider | Products | Operations | Verification of payment | Limits / notes | Status |
|---|---|---|---|---|---|
| SSLCommerz | BDT checkout | create session, validate by validation API, refund | server-side validation API call, amount and currency checked; redirect ignored | live needs store id/password and IPN URL registered | Verified against fake. **BLOCKED** for live |
| aamarPay | BDT checkout | initiate, verify by transaction lookup | transaction lookup | needs store id and signature key | Verified against fake. **BLOCKED** for live |
| shurjoPay | BDT checkout | token, initiate, verify | verify call | needs merchant credentials | Verified against fake. **BLOCKED** for live |
| Stripe | cards, international | PaymentIntent/Checkout, webhook signature, refund | signed webhook plus retrieve | only for entities that are eligible; test keys first | Verified against fake. **BLOCKED** for live |
| PayPal | international | order create/capture, webhook | capture status | gated by availability in the merchant's country | Verified against fake. **BLOCKED** for live |
| Bank transfer | any currency | customer report, staff confirm or reject | staff confirmation (four-eyes optional) | manual | **PASS** (no provider) |
| Account balance (wallet) | any currency | pay in one step | ledger posting in one transaction | refuses when short | **PASS** |
| Dev sandbox | tests only | approve/decline page, signed notification | signed notification | refused by the production guard | **PASS** (development only) |

All gateways: payment activates a service only after provider-side confirmation; duplicate and forged notifications change nothing (tests); amount mismatch holds the payment for review; failed attempts leave the order open.

## Hosting control panels (`Hosting`)

| Provider | Operations | Notes | Status |
|---|---|---|---|
| cPanel/WHM | create, suspend, unsuspend, terminate, change package, password, usage | API token | Verified against fake. **BLOCKED** live |
| Plesk | same set | REST/XML API key | Verified against fake. **BLOCKED** live |
| DirectAdmin | same set | login key | Verified against fake. **BLOCKED** live |

Failure handling: provisioning jobs are idempotent, retried with back-off on the `provisioning` queue, and a final failure marks the service *failed* and alerts staff; the order does not claim success.

## Compute (`Compute`, `Gpu`, `Servers`)

| Provider | Products | Operations | Notes | Status |
|---|---|---|---|---|
| Proxmox VE | VPS, GPU passthrough nodes | create, power, rebuild, console, snapshot, backup, metrics (per provider capabilities) | API token; per-node capacity | Verified against fake. **BLOCKED** live |
| Hetzner Cloud | cloud servers | same | token; project-scoped | Verified against fake. **BLOCKED** live |
| Hetzner Robot | dedicated servers | order status, reset, rescue | webservice user | Verified against fake. **BLOCKED** live |
| SolusVM 2 | VPS | same | API token | Verified against fake. **BLOCKED** live |
| Virtualizor | VPS | same | API key/pass | Verified against fake. **BLOCKED** live |

A server is reported created only after the provider returns it (`provider_ref` stored). Customers never see provider credentials or arbitrary host commands; the agent endpoint accepts only signed metrics.

## Domains (`Domains`)

| Provider | Operations | Status |
|---|---|---|
| DNSimple (registrar) | availability, register, renew, transfer, contacts, nameservers, DNS, DNSSEC, EPP code | Verified against fake. **BLOCKED** live |

Availability and registration are shown only from the registrar answer. Other registrars: **not built**.

## Email (`EmailServices`)

| Provider | Role | Status |
|---|---|---|
| Mailcow | mailboxes, domains, DKIM, quota | Verified against fake. **BLOCKED** live |
| Postmark | transactional mail, bounce/complaint webhooks | Verified against fake. **BLOCKED** live |
| SMTP relay | transactional fallback | works with any SMTP; not live-tested |

## AI (`Ai`)

| Provider | Status |
|---|---|
| Anthropic | Verified against fake. **BLOCKED** live (needs API key) |
| OpenAI-compatible | Verified against fake. **BLOCKED** live |
| Scripted double | tests only; refused in production |

AI cannot refund, change payment details, change permissions or run host commands: proposals only, executed after a person approves with a policy check (tests: `Ai/ApprovalTest`).

## Marketing and tracking (`Marketing`)

Google Tag Manager / GA4 and Meta pixel tags behind a consent manager: implemented, not live-tested. Server-side conversion upload to Meta: implemented against a fake; Google Ads server-side upload: **not built**.

## Not built

Razorpay, Adyen, Mollie, Square, Paddle, 2Checkout; other registrars; Prometheus metrics inside the application (the deploy package monitors through blackbox probes, exporters and logs).

# Cart, checkout and order management (Phase 07)

## Customer flow

Each step names the code that runs it.

1. **Browse, select and configure.** Product pages and the configuration wizard.
2. **Add to cart.** `POST /cart/items`.
3. **Sign in or register.** The guest cart is merged into the account cart (`POST /cart/claim`).
4. **Checkout.** `POST /organizations/{org}/checkout`.
5. **Payment.** `POST …/orders/{id}/payments`.
6. **Verification.** Done by the provider, never by the browser redirect.
7. **Order paid.**
8. **Provisioning.** `StartFulfilment`, then provisioning jobs.
9. **Activation.** An adapter's success or staff confirmation.

**Cart**
- A cart stores configurations, never prices. Every read re-prices every item through the Phase 06 pricing engine (plans) or the TLD price list (domains).
- One cart can hold several services, domain registrations and domain transfers, each with options, add-ons, billing cycle and quantity.
- One promotion code applies across the whole cart.
- The cart also carries the currency and the billing country (for tax).
- A guest cart is identified by a random 48-character token. Only its SHA-256 hash is stored, and the browser keeps the token in an httpOnly cookie.

**Checkout**
- Collects contact, company (name and tax ID), billing address, payment method and acceptance of the Terms of Service.
- The accepted terms version and time are stored on the order.
- Billing addresses in countries flagged as sanctioned (a staff-maintained list) are refused.
- Placing an order requires a verified email address and the `services.manage` organisation permission.

**Order tracking**
- `/account/orders` shows a progress bar (placed → paid → setting up → active), each item's status, payment attempts and a customer-facing timeline.
- Internal staff notes are never shown to the customer.

## Order states

`pending → awaiting_payment → paid → processing → provisioning → active`, plus `failed`, `cancelled` and `refunded`.

| From | To |
|---|---|
| pending | awaiting_payment, paid (zero total), cancelled |
| awaiting_payment | paid, cancelled |
| paid | processing, refunded |
| processing | provisioning, active, failed, refunded |
| provisioning | active, failed, refunded |
| failed | provisioning (retry), cancelled, refunded |
| active | refunded |

`OrderStateMachine::transition()` is the only writer of `orders.status`.

- **Each transition:** takes a row lock, is checked against the table above, and writes an append-only `order_status_history` row and an outbox event.
- **`paid`:** additionally requires verified payments allocated to the order's invoice that cover its total.
- **Database backstops:** a status CHECK, `paid_at` must be set for paid-or-later statuses, and history rows cannot be deleted.
- **Holds:** a hold pauses fulfilment. It never stops a payment from being recorded or an order from being cancelled.

## Safety

| Risk | Guard |
|---|---|
| Duplicate checkout (double click, retry, two tabs) | Idempotency-Key replay. The cart row is locked. A cart already converted returns its existing order (`meta.duplicate`). |
| Stale or tampered prices | The cart is re-priced on every read and again inside checkout. `expected_total_minor` must match, otherwise 409 `checkout.price_changed` with the new totals. |
| Overselling capacity | Unpaid and not-yet-provisioned order items hold capacity, under an advisory lock during checkout. |
| Faked payment success | Return URLs and notification bodies never decide anything. `PaymentService::confirm()` acts only on the provider's own answer (a server-to-server query or a signed notification), a staff confirmation, or a wallet debit. |
| Duplicate notifications or confirmations | `gateway_webhook_events` is unique per provider event. `confirm()` locks the payment and is idempotent. The provider transaction id is unique per gateway. |
| Wrong amount or currency | The payment is held for review (`needs_review`), not applied. |
| Payment after cancellation, or a second payment | Recorded and credited to the account balance, then flagged for staff. Money is never lost. |
| Two live attempts | A partial unique index allows one open attempt per order. A new attempt cancels the previous one. |
| Refund abuse | Two people: requester and approver must differ. Nothing is sent automatically. A refund to the original method is completed only when staff record the provider or bank reference. |

## Payment methods (`payment_gateways`, admin: Payment methods)

| Driver | Status | How it is verified |
|---|---|---|
| `wallet` (account balance) | On | Debit and confirmation in one transaction, with a ledger entry |
| `bank_transfer` | Off until staff enter the bank instructions | The customer reports their transfer reference. Billing staff (`payments.verify`) confirm the amount against the bank statement. |
| `sslcommerz` | Off until a store ID and password are entered | SSLCommerz Order Validation API or transaction query. Risk-flagged payments go to review. |
| `sandbox` | Development and testing only. The API refuses to boot with it on in production. | Its own session records, a test payment page and HMAC-signed notifications |

**SSLCommerz status:** built against SSLCommerz's published v4 API and tested only against recorded responses. It must be run end to end in SSLCommerz's sandbox, with your merchant account and test mode on, before going live. Credentials are encrypted at rest and never returned by the API.

## Fulfilment

- A paid order creates one service per ordered instance, a domain record (pending registration or transfer) for each domain item, and one provisioning job per service (keyed so it is never created twice).
- No provider automation exists yet. `AdapterRegistry` maps every provider to `ManualAdapter`, so jobs wait in the admin console.
- Staff with `services.manage` complete an item (provider or registrar reference, with an explicit confirmation), mark it failed (with a reason), or retry it.
- Services become active and subscriptions start only at completion.
- The order becomes active when every item is active, or failed when something failed and nothing is still running.

## Admin

**`/admin/orders`**
- Queues: transfers to verify, payments in review, waiting to be set up, on hold, refunds to decide.
- Search by order number, email, organisation or payment reference.
- Cart statistics.

**Order page**
- Items with services and provisioning jobs, payment attempts, refunds and the full timeline, with internal entries marked.
- Every action needs a reason and is written to the order timeline and the audit log.

| Action | Permission |
|---|---|
| Hold, release, cancel, notes | `orders.manage` |
| Confirm or reject a bank transfer, clear a review | `payments.verify` (new; billing role) |
| Complete, fail, retry provisioning | `services.manage` |
| Request a refund | `refunds.request` |
| Approve a refund, mark it sent | `refunds.approve` |
| Payment method settings | `system.settings` |

## Scheduled housekeeping (`routes/console.php`)

**`nelsis:orders:expire-unpaid`** (every 15 minutes)
- Cancels orders past their payment window: voids the invoice with a reversing ledger entry, releases the promotion redemption and capacity, and emails the customer.
- Before cancelling, open provider payments are checked once more, so a last-minute payment is kept.
- Orders with a reported bank transfer wait for staff instead.

**`nelsis:carts:sweep`** (hourly)
- Sends one idle-cart reminder, only to signed-in customers who opted in to marketing email.
- Expires old carts: guest carts are deleted, account carts are marked abandoned (and purged after 90 days).

## Configuration

| Setting | Default | Meaning |
|---|---|---|
| `ORDER_PAYMENT_WINDOW_HOURS` | 72 | Default payment window. Each gateway can override it (bank transfer seeds 120). |
| `CART_TTL_DAYS` | 30 | How long a cart lives |
| `CART_REMINDERS` | true | Send idle-cart reminders |
| `CART_REMINDER_AFTER_HOURS` | 24 | Idle time before the reminder |
| `ORDER_BILLING_ENTITY` | (blank) | The billing entity that issues order invoices. Needed only when more than one is active. |
| `TERMS_VERSION`, `TERMS_URL`, `REFUND_POLICY_URL` | | Terms shown and recorded at checkout |
| `PAYMENTS_SANDBOX` | false | Development payment sandbox. Must be false in production. |

**Billing entity:** checkout is closed (503 `billing.not_configured`) until a real billing entity exists:

```
php artisan nelsis:billing-entity NCL --name="Nelsis Limited" --legal-name="…" --tax-number="…" --line1="…" --city=Dhaka --country=BD
```

## Demo data (local and testing only)

`DemoCommerceSeeder` adds:
- a labelled development billing entity (`DEV`)
- the payment sandbox
- demo bank-transfer instructions that point to no real account

## Not covered yet

- Automated provisioning at providers (needs provider APIs).
- Online domain registration and availability (needs a registrar connection). Domain names are sold with the disclosure that availability is confirmed after payment and the domain is refunded if it is unavailable.
- Paying renewal invoices online.
- bKash, Nagad and Stripe drivers.
- Refunds through provider APIs (staff send them manually and record the reference).
- Tax exemptions such as reverse charge.

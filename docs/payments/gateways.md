# Payment gateways: evaluation, architecture and what is verified

Phase 13 turns the payment layer from one provider (SSLCommerz) plus a sandbox into a set of adapters behind one interface. The billing
engine (`PaymentService`, ledger, invoices, orders) does not know which provider took the money; adding a provider never changes it.

## Provider evaluation

| Provider | Decision | Notes |
|---|---|---|
| SSLCommerz | **Built** (hardened) | Session init, validation API (never the redirect), refund and refund-query API. BDT plus the other currencies it lists. |
| aamarPay | **Built** | `jsonpost.php` session, `trxcheck` server-side check. BDT and USD. No documented refund API, so refunds are manual. |
| shurjoPay | **Built** | Token, `secret-pay`, `verification`. BDT only. Sends no webhook, so confirmation is on return and by the scheduled check. No documented refund API: manual. |
| Stripe | **Built**, eligibility-gated | Checkout Sessions, signed webhooks, Refunds API with idempotency keys. **Stripe is not available to merchants registered in Bangladesh**; use it only with a Stripe account in a supported country. |
| PayPal | **Built**, availability-gated | Orders v2 (create, capture), webhook verification through PayPal's API, refunds. Business accounts in Bangladesh cannot receive payments from PayPal; check the account you hold. 24 settlement currencies (BDT is not one). |
| Razorpay, Adyen, Mollie, Square, Paddle, 2Checkout | Evaluated, **not built** | Each fits the interface. None was built because their contracts could not be checked against documentation in this phase, and an unverifiable adapter is worse than none. Merchant eligibility differs for each. |

## The common interface

```
GatewayDriver            ready(), start(), verify(), notification()          (every method: bank transfer, wallet, sandbox, providers)
ProviderGateway          + supportedCurrencies(), health(), credentialFields(), signsNotifications()   (online providers)
RefundsViaProvider       + refund(), refundStatus(), refundIsIdempotent()                               (providers with a refund API)
```

`GatewayRegistry` maps a driver name to a class. Extra drivers can be registered from configuration (`nelsis.payments.drivers`) without
touching the engine; `tests/Feature/Payments/GatewayLifecycleTest.php` proves a new driver completes a payment, ledger entry and
fulfilment with no engine change.

### To add a gateway
1. Write a class implementing `GatewayDriver` (and `ProviderGateway`, `RefundsViaProvider` as they apply). Use `Concerns/CallsProvider`.
2. Register it in `config('nelsis.payments.drivers')` (or `GatewayRegistry::DRIVERS`).
3. Add a seeder row (disabled, sandbox mode) and fakes-based tests like `ProviderAdaptersTest`.
4. Do not add provider names anywhere in the billing code.

## Rules enforced in code

- **Only the provider decides.** A payment is confirmed from the provider's own API answer (or a webhook that is then confirmed with the
  provider again). Query strings, POST bodies and redirects are never trusted. `PaymentService::confirm` is the single funnel: it checks
  amount and currency, allocates to the invoice, posts the ledger and only then moves the order. A mismatch holds the payment for review.
- **Duplicate protection.** Webhook events are stored once per `(gateway, event id)` with a unique index; a replay is acknowledged and
  ignored. `confirm()` locks the payment row and is idempotent, so a callback racing a webhook posts one ledger entry.
- **Signatures.** Stripe: `Stripe-Signature` HMAC-SHA256 over `t.body`, 300 s tolerance, any one `v1` may match, events from the other mode
  are refused. PayPal: PayPal's verify-webhook-signature API, certificate host must be `*.paypal.com`. SSLCommerz, aamarPay and shurjoPay
  do not sign usable notifications, so their notifications are only a prompt to ask the provider.
- **Failed and lost callbacks.** `nelsis:payments:reconcile` (every 10 minutes) asks the provider about open payments older than 20 minutes,
  closes ones nobody finished after 36 hours, and follows refunds that are still processing. A provider outage never cancels a payment.
- **Refunds.** Four-eyes request and approval. For Stripe, PayPal and SSLCommerz the approved refund is sent through the API by a job.
  Stripe and PayPal requests carry an idempotency key, so a lost answer is simply asked again. SSLCommerz requests are not idempotent: an
  unclear answer is **never re-sent**; the refund is held with `needs_review` until staff check the provider dashboard. aamarPay and
  shurjoPay refunds are recorded by staff after they send them from the provider's dashboard.
- **Currencies.** A gateway is offered only for currencies both the provider supports and staff enabled; staff cannot enable more than the
  provider supports.
- **Health.** `nelsis:payments:health` (every 5 minutes) calls each enabled provider's cheapest authenticated endpoint. Three failures in a
  row remove the gateway from checkout (customers see the other methods); one success puts it back. aamarPay's check proves reachability only.
- **Secrets.** Credentials are encrypted, write-only and stored per mode. They are never returned, logged or sent to the browser. Card data is
  never seen: every provider here is a hosted page.

## Sandbox first, live only on proof

Each provider holds a sandbox and a live credential set. A new gateway starts disabled, in sandbox mode. Going live (`POST
staff/payment-gateways/{code}/go-live`) requires all of:

1. The environment is in `nelsis.payments.live_environments` (default: `production`). Live gateways are also hidden from checkout elsewhere.
2. Every required live credential is entered; for Stripe a key of the matching mode.
3. A sandbox payment was confirmed by the provider itself (`integration_verified_at`, set automatically; reset when sandbox credentials change).
4. A health check with the **live** credentials succeeds.
5. Staff type the gateway's code to confirm.

Nothing else switches a provider to live. Switching back to the sandbox is one click.

## Go-live checklist
- [ ] Run a full sandbox payment (and a refund where the API supports it) and look at it under Payments.
- [ ] Register the notification URL shown on the payment methods page with the provider (Stripe, PayPal, SSLCommerz IPN, aamarPay).
- [ ] Enter live credentials; run the health check.
- [ ] Confirm the scheduler is running (`php artisan schedule:work`, or the cron entry) so reconciliation and health checks happen.
- [ ] Use Go live from the production system. Make one small real payment and refund it.

## Webhook URLs
`POST /api/v1/payments/notifications/{gateway code}` (stripe, paypal, sslcommerz, aamarpay). Customer returns that arrive as a POST
(SSLCommerz, aamarPay) go to `/api/v1/payments/return/{gateway}/{payment}/{success|fail|cancel}`, which ignores the request entirely and
redirects to the stored return page, where the customer's browser asks the API to check with the provider.

## Verified against official documentation, and not
Verified: Stripe Checkout, Stripe-Signature scheme, Refunds API and idempotency; SSLCommerz session, validation and refund APIs; shurjoPay
token, `secret-pay` and `verification` codes (1000/1001/1002); aamarPay `jsonpost.php`, `trxcheck` and `pay_status`; PayPal OAuth, Orders v2,
capture, refunds and webhook verification (from PayPal's OpenAPI schemas).

**Not verified (no sandbox credentials were available, so no adapter has run against a live sandbox):**
- SSLCommerz: the IPN hash algorithm (so the IPN is not gated on it) and the exact health response shape.
- aamarPay: amount fields for non-BDT payments, whether notifications can be authenticated, a credentials-only health call.
- shurjoPay: production and sandbox base URLs (configurable in `nelsis.payments.shurjopay`), header format, and whether `customer_order_id` carries the prefix (both forms are accepted).
- PayPal: parts of the capture response and the refund status enum; the currency list must be checked against the merchant account.
- Stripe: merchant eligibility for your country.

All adapters are tested against recorded or faked responses only. Run a sandbox payment for each provider before relying on it.

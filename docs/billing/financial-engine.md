# Billing, subscriptions and the financial engine (Phase 08)

This document describes how NELSIS CLOUD bills customers: invoices, subscriptions and renewals,
usage and hourly billing, account balances, late payments, tax and currencies, and how the ledger
keeps the books correct. Code lives in `apps/api/app/Modules/Billing` and
`apps/api/app/Modules/Subscriptions`. The customer pages are under `/account/billing`, and the staff
console is under `/admin/billing`.

## Principles the code enforces

- **Money is never a float.** Amounts are `DECIMAL(19,4)` with an ISO currency code. They are handled
  with `Brick\Money`/`BigDecimal` in PHP and as integer minor units in the API and the browser.
- **Posted records are never edited.** Database triggers enforce this:
  - An issued invoice cannot change its number, customer, currency, amounts, dates, lines or period,
    and it cannot be deleted.
  - Ledger entries, credit notes and usage records are append-only.
  - Corrections are new documents: a credit note, or a void that posts a reversing ledger entry.
- **Every money movement is a balanced double-entry transaction.** The poster refuses unbalanced
  lines, and a deferred database trigger checks the balance again at commit. Each transaction has a
  unique idempotency key, so retrying it changes nothing.
- **Nothing is charged twice.** Duplicates are blocked in several ways:
  - Every invoice that a job creates has a deterministic idempotency key (unique in the database):
    - `renewal:{subscription}:{period start}`
    - `usage:{subscription}:{YYYY-MM}`
    - `template:{id}:{run}`
    - `order:{id}`
    - `deposit:{org}:{key}`
  - Customer and staff money-moving requests need an `Idempotency-Key` header.
  - A partial unique index allows only one open payment attempt per invoice.
  - Paying a paid invoice is refused.
- **A payment counts only when the provider confirms it.** A browser redirect is never enough;
  `PaymentService::checkReturn` asks the provider.
- **Every staff correction needs a reason and is audited.** This covers credit notes, voids,
  extensions, credits, reversals, reinstatements and policy changes.

## Ledger accounts

| Code | Account | Normal side |
|---|---|---|
| 1000 | Gateway cash (clearing) | Debit |
| 1010 | Bank | Debit |
| 1100 | Accounts receivable | Debit |
| 2000 | Customer wallets (one sub-ledger per wallet) | Credit |
| 2100 | Deferred revenue | Credit |
| 2200 | Tax payable | Credit |
| 2400 | Refunds payable | Credit |
| 4000 / 4100 / 4200 / 4300 | Revenue: hosting & servers / domains / email & add-ons / services | Credit |
| 4900 | Discounts and credits given | Debit |
| 5900 | FX differences | Debit |

Typical postings:

| Event | Debit | Credit |
|---|---|---|
| Invoice issued | 1100 total | 4xxx per line, 2200 tax |
| Payment received (gateway / bank) | 1000 / 1010 | 1100 |
| Paid from balance | 2000 | 1100 |
| Deposit paid (add funds) | 1100 | 2000 (the deposit invoice carries no revenue or tax) |
| Credit note to the invoice / to the balance | 4900 + 2200 (tax share) | 1100 / 2000 |
| Staff credit to the balance | 4900 | 2000 |
| Void / reversal | mirror of the original, linked by `reverses_transaction_id` | |

## Invoices

Every invoice has the following:

- A unique number (`PREFIX-YYYY-NNNNNN`, gap-free per billing entity and year). The year is taken
  in the billing timezone, so 00:30 on 1 January in Dhaka is next year.
- A snapshot of the customer and billing address.
- Line items, each with its own tax (resolved from the customer's country and the line's tax class).
- A tax breakdown, the currency, the payment status and the due date.

**Invoice kinds:**

- `one_time`: raised by staff.
- `recurring`: raised from a template.
- `renewal`: the next subscription period, billed in advance.
- `usage`: hourly servers and metered extras, billed monthly in arrears.
- `order`: raised at checkout.
- `deposit`: adding funds; tax-free.
- `proration`: an upgrade within a period.

**PDF, download and email:**

- The PDF is generated on request by a dependency-free writer (`App\Core\Pdf\PdfDocument`), with
  the brand colour, tax breakdown, payments and credit notes. Nothing is cached, so it always
  matches the database.
- Customers download it from the invoice page; staff download it from the console. Both go through
  Next.js route handlers that keep the session in an httpOnly cookie.
- When an invoice is issued (after commit), `DeliverInvoice` emails it with the PDF attached. It
  goes to the organisation's billing email, or else to its owner and billing members. Re-sending is
  rate-limited.

## Subscriptions

| Model | When billed | How |
|---|---|---|
| `advance` (monthly, quarterly, 6-monthly, yearly, 2-year, 3-year) | `renewal_lead_days` before the period ends | One renewal invoice per period. On payment the period moves on from the old end date, keeping the anchor day (a period that starts on the 31st ends on the 28th/29th in February and the 31st again in March) |
| `hourly_arrears` (cloud servers) | After each calendar month closes, in the billing timezone | One `instance_hours` usage record per running hour, then one usage invoice per month at the hourly price |

The steps of an advance renewal:

1. The billing run raises the invoice.
2. If the organisation has auto-pay on and enough balance, the invoice is paid from the balance at
   once. Otherwise it waits for the customer.
3. Payment advances the period and applies any plan change scheduled for that date.

Hourly accrual behaves as follows:

- It is idempotent. The key `hourly:{sub}:{UTC hour}` is unique, and rows are inserted with
  `insertOrIgnore`.
- It catches up to 72 missed hours after an outage.
- Only active subscriptions whose service is active accrue.

### Metered usage

Staff add metered prices per plan, metric and currency, with an included quantity. A new price
closes the previous one, and the history is kept. Usage arrives in two ways: from the hourly
accrual, or via `POST /staff/billing/usage`, keyed so that a repeated import is ignored. If the
same key comes back with a different quantity, the request is refused.

At month end:

- Quantities above the included amount are billed at the price in force.
- Included usage shows on the invoice at zero.
- Usage with no price is reported in the run result and left unbilled. It is never billed at a
  guessed price.

### Plan changes and proration

`previewChange` computes the fraction of the period left. From it:

- An **upgrade** charges `(new − current) × fraction` on a `proration` invoice. The plan changes
  when that invoice is paid.
- A **downgrade** is either:
  - scheduled for the end of the period, in which case the renewal is priced at the new plan; or
  - applied now, with `(current − new) × fraction` credited to the balance.

The customer confirms the amount they were shown. If it would now be higher, the request returns
`409 subscription.charge_changed` with the fresh preview. Customers can withdraw a pending change;
withdrawing an unpaid upgrade voids its invoice.

## Account balance (wallet), credits, deposits and refunds

- **Add funds:** the customer chooses an amount within the limits (BDT 500–500,000; USD 5–5,000).
  This creates a `deposit` invoice and a payment with the chosen gateway (never the balance itself).
  The balance is credited only when the payment is confirmed.
- **Staff credit:** goodwill or service credit (permission `wallets.adjust`) posts 4900 → 2000.
  While unspent, it can be reversed with a reversing entry. Reversing it twice does nothing.
- **Refunds of invoice payments:**
  - They use the Phase 07 four-eyes flow: one person requests, another approves.
  - Settling a refund creates a `refund` credit note with a proportional tax share.
  - When all of an invoice's payments are refunded, the invoice becomes `refunded`.

## Late payment

The policy is set in the console. It is stored in settings group `billing`, falls back to the
values in `config/nelsis.php`, and is cached:

| Setting | Default |
|---|---|
| Invoice renewals early by | 7 days |
| Due after | 7 days |
| Grace after due | 7 days |
| Ask staff to terminate after suspension | 30 days |
| Reminders before / after the due date | 7, 3, 1 / 1, 3, 7 days |

The dunning step runs every hour:

1. Open invoices past their due date become `overdue`, and their subscriptions become `past_due`.
2. Reminders are recorded in `invoice_reminders`, which is unique per invoice and milestone. When
   several milestones are due at once, only the latest is emailed, and none is ever sent twice.
3. After the grace period (or a per-subscription `grace_until` set by staff), the subscription and
   service are suspended (reason `overdue`). A manual `suspend` provisioning job is queued for the
   operations team.
4. After `terminate_after_days` of suspension, a `terminate` job is queued with
   `requires_confirmation`. **Nothing is terminated automatically.**
5. Paying the overdue invoice reinstates the subscription and service, and queues an `unsuspend`
   job.

## Tax, currencies and exchange rates

- Tax is resolved per line by `TaxResolver`, from the customer's country and the product's tax
  class. Inclusive and exclusive rates are both supported, and the rate and name are stored on each
  line.
- Currencies switched on in the console replace `ENABLED_CURRENCIES` at boot. The list is cached
  for 10 minutes; if the database is unavailable, the environment value is used. The default
  currency cannot be switched off, and neither can a currency with active subscriptions, balances
  or open invoices.
- Exchange rates are entered by staff with an effective time and a note. They are used **only for
  reporting** (analytics and each invoice's `fx_rate` to the reporting currency); customers are
  always charged in the invoice currency. The latest rate on or before a date applies. If only the
  opposite pair exists, its inverse is used. If neither exists, the amount is reported as
  unconverted rather than guessed.

## The billing run

`php artisan nelsis:billing:run` is scheduled every hour at :05, `withoutOverlapping` and
`onOneServer`. A Postgres advisory lock makes it single-flight across servers.

Its steps run in this order:

1. `accrue_hourly`
2. `apply_schedules`
3. `renewals`
4. `usage_invoices`
5. `recurring_invoices`
6. `dunning`

Each step writes one row in `billing_runs` per UTC hour (unique on job and hour), so a repeated run
in the same hour skips it. Each step is also idempotent in its own right. `--at=` replays an hour in
the past; future times are refused. Staff can view the run log and trigger a run from the console.

**Timezones:** stored timestamps and subscription periods are UTC. Calendar boundaries are taken in
`BILLING_TIMEZONE` (default `Asia/Dhaka`, which has no daylight saving time). These boundaries are
invoice years, usage months, recurring-invoice days (local midnight on the anchor day, 1–28) and
analytics months. The timezone name is validated against the system list before use.

## Reports

- **Revenue analytics** (`analytics.view`):
  - monthly recognised revenue from the ledger, plus invoiced and collected amounts
  - MRR (for hourly servers: last month's hours × price) and ARR
  - churn this month
  - receivables aging
  - revenue by account
  - balances held for customers
  - Totals are converted to `REPORTING_CURRENCY`, and currencies with no rate are listed.
- **Books integrity** (`payments.view`) checks:
  - trial balance per currency
  - every transaction balanced
  - receivables per organisation match open invoices
  - wallet balances match the ledger
  - every verified payment and every issued invoice is posted
  - every void has its reversal
- **Statement reconciliation** (`payments.verify`): import a gateway settlement CSV (transaction
  id, amount, currency). Each line is matched against verified payments as `matched`,
  `missing_local`, `missing_gateway` or `amount_mismatch`. Items can be resolved with a note.
- **Accounting exports** (`billing.export`): CSV files streamed from the API, at most 400 days per
  export. They are formula-injection safe and have separate debit and credit columns:
  - general journal
  - trial balance
  - invoices
  - credit notes
  - payments
  - tax by rate

## API

Customer endpoints, under `/api/v1/organizations/{organization}/billing/` (`billing.view` to read,
`billing.manage` to act). Endpoints marked "key" need an `Idempotency-Key` header:

| Method | Path | Notes |
|---|---|---|
| GET | `invoices/{id}` | Detail: payment methods, tax breakdown, credit notes |
| GET | `invoices/{id}/pdf` | PDF download |
| POST | `invoices/{id}/pay` | Key |
| POST | `invoices/{id}/payments/{p}/check` | |
| POST | `invoices/{id}/payments/{p}/bank-transfer` | |
| POST | `invoices/{id}/resend` | |
| GET | `credit-notes/{id}/pdf` | |
| POST | `wallet/deposits` | Key |
| GET | `subscriptions/{id}` | |
| POST | `subscriptions/{id}/change-preview` | |
| POST | `subscriptions/{id}/change` | Key |
| DELETE | `subscriptions/{id}/schedules/{s}` | |
| GET / PATCH | `settings` | |

Staff endpoints are under `/api/v1/staff/billing/`, with the staff middleware chain (IP allow-list,
MFA, activity timeout) and per-route permissions: invoices, subscriptions, wallets, usage, metered
prices, recurring templates, policy, exchange rates, currencies, analytics, reconciliation, exports
and runs. The OpenAPI document `docs/api/backend.openapi.json` lists every route and its request
fields.

## Running and testing

```bash
cd apps/api
php artisan migrate                      # adds the Phase 08 schema
php artisan nelsis:billing:run           # one billing run now (normally the scheduler does this)
php artisan nelsis:billing:run --at="2027-05-01 00:10"   # replay a past hour (UTC)
php artisan test tests/Feature/Billing   # invoice engine, subscriptions, reports
bash ../../e2e/run.sh tests/billing.spec.ts
```

## Not built yet

- Card **auto-charge** for renewals needs tokenised cards from a gateway that supports them. No
  tokenisation is built or verified yet, so renewals are paid from the balance or by the customer.
- Revenue is recognised **when the invoice is issued**. Deferred-revenue schedules (2100) for
  annual plans are not yet split by month.
- Exchange rates are entered by hand; no rate feed is connected.
- Provisioning jobs (suspend, unsuspend, terminate, resize) remain **manual** for the operations
  team until a provider integration is verified.

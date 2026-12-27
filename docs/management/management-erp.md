# Phase 16: Super Admin, Management ERP and Business Intelligence

The staff console at `/admin` is the single control surface. Every setting, threshold and permission is stored in the database; nothing here needs a deployment to change.

## What was built

| Area | Where | Permission |
|---|---|---|
| KPI dashboard (15 figures, 7/30/90/365-day periods, revenue chart, attention list, product/capacity/provisioning/failed-order/domain/marketing tables) | `/admin` | `analytics.view` |
| Module hub (29 modules, dimmed if you lack the permission) | `/admin/modules` | any staff |
| Customer CRM: 360° view, notes, tags, status, parent company | `/admin/crm`, `/admin/crm/{id}` | `customers.view` / `customers.manage` |
| Multi-company (parent → subsidiaries, one level, cycle-checked) and enterprise accounts | `/admin/crm/enterprise` | `customers.manage` |
| Custom quotations (draft → approval → sent → accepted/declined/expired → invoiced) | `/admin/quotations` | `quotes.manage` (+ `billing.manage` to invoice) |
| Customer quotation view and accept/decline | `/account/quotations` | `billing.view` / `billing.manage` |
| Resellers: tiers, customers, contract-price discounts | `/admin/resellers` | `resellers.manage` |
| Affiliate finance: accrual, approve/reverse, payouts, mark paid | `/admin/affiliates` | `affiliates.manage` |
| Approval workflows (four-eyes) | `/admin/approvals`, policies in `/admin/system#policies` | `approvals.view`, policy's approver permission |
| 16 reports with filters and CSV export | `/admin/reports` | `analytics.view`; export `reports.export` |
| Security center | `/admin/security-center` | `security.view` |
| Manual and failed provisioning queue | `/admin/provisioning` | `services.view` |
| Database-backed settings (site, billing, management, security) | `/admin/system` | `system.settings` |
| Campaigns, leads, CMS pages, posts, redirects, feature flags, affiliates, abuse reports | `/admin/manage/{resource}` | per resource |

Products, pricing, hosting, VPS/VDS/GPU, domains, email, infrastructure providers, support, staff, roles, AI and notification templates reuse the screens from phases 03–15 and are linked from the hub.

## Design rules

- **Settings** live in the `settings` table behind `SettingsRegistry`. Each key has a type, bounds and a default; an invalid value is refused with a message, an empty value restores the default. Changes are audited.
- **Approvals.** A policy row (action, threshold, currency, approver permission, expiry) switches four-eyes on. No row, or a disabled row, means the action runs directly. Whitelisted actions: `wallet.credit`, `quotation.send`, `reseller.apply_discount`. The requester can never decide their own request (enforced in code and by a database check). Expired requests return 410.
- **Reports** are read-only SQL. CSV export is logged in `report_exports` and the audit log; cells that start with `= + - @` are neutralised against spreadsheet formula injection.
- **Money** is decimal with a currency code everywhere, including quotation lines.
- **Affiliate payouts** are bookkeeping. "Paid" is recorded by staff after an external transfer, with a reference. No money moves from the platform.

## Commands

```
php artisan nelsis:affiliates:accrue     # daily 02:20, safe to repeat (unique per affiliate + order)
php artisan nelsis:approvals:expire      # hourly at :25
php artisan db:seed --class=AccessControlSeeder --force        # new permissions: reports.export, approvals.view, resellers.manage
php artisan db:seed --class=ManagementReferenceSeeder --force  # default approval policies
```

Default approval thresholds (wallet credit, quotation send) are starting values scaled for the reporting currency. Administrators change them in `/admin/system#policies`.

## Limits to know

- Manual provisioning is a queue over the existing order-item actions, not a separate flow.
- No supplier cost data exists, so there are no margin reports.
- A reseller discount is applied as contract prices and must be applied explicitly (approval-gated by default).
- Exports are CSV only. Quotation notification is email only.
- Multi-company is admin-side grouping, one level deep, not consolidated billing. Enterprise accounts are records, not contract enforcement.
- KPIs are computed live and cached for 60 seconds. MRR excludes hourly servers. Marketing conversion counts only identified organisations.

## Verification

Pest: 578 tests (29 new in `tests/Feature/Management`). Playwright: `e2e/tests/management.spec.ts` (6 journeys). Migration rollback, Pint and Larastan are clean.

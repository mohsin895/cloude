# Product catalog, packages and pricing engine (Phase 06)

Every product, package, attribute, price, discount, tax rule and availability figure lives in PostgreSQL and is managed in the admin console (**Catalog & pricing**). The website, the configuration wizard, comparison, search, recommendation and the pricing engine all read the same rows.

## Model

| Concept | Tables | Notes |
|---|---|---|
| Categories | `product_groups` | Visible flag, summary, order |
| Products | `products` | `attribute_set` (hosting, server, gpu, email, ssl, backup, cdn, generic), `visibility` (public / unlisted / hidden), `requires_location`, `quote_only`, `tax_class`, search keywords |
| Packages (plans) | `plans` | Status, visibility, availability (available / limited / sold out / quote), features |
| Package attributes | `catalog_attributes`, `plan_attribute_values` | Typed definitions per attribute set: integer, decimal, text, boolean, choice, list. Values can be "unlimited" and can carry wording ("Unmetered"). Flags: shown on cards, comparable, filterable |
| Billing cycles | `billing_cycles` | The seven cycles the billing engine understands. Staff edit the label, order and whether a cycle is offered. Price tables reference it by foreign key |
| Plan prices | `plan_prices` | Per cycle, currency and (optionally) pricing region, with setup fee and an effective window. Promotional windows carry `regular_amount` and a label |
| Configurations | `configurable_options`, `configurable_option_values`, `option_prices` | Choose-one, quantity (with min, max and step) and yes/no options. They can be limited to some plans. Values have recurring prices and setup fees. A value with no price rows is included free |
| Add-ons | `addons`, `addon_product`, `addon_prices` | Recurring or one-time, offered per product, with a maximum quantity and a tax class |
| Discounts and promotions | `coupons` | Code or automatic. Percent, or fixed amount in a currency. Scope: products, plans, cycles, add-ons, setup fees. Duration: first payment, N periods, or for the life of the subscription. Also: minimum term, countries, total and per-customer limits, new customers only, stacking, priority, start and end dates |
| Regional pricing | `pricing_regions`, `plan_prices.pricing_region_id` | A region is a group of countries. A country belongs to at most one active region |
| Currency pricing | `plan_prices.currency` etc. | Prices exist only where staff set them. Nothing is converted with exchange rates |
| Tax rules | `tax_rates` | Country, optional region, optional tax class, inclusive or exclusive, priority, effective dates |
| Availability | `plan_locations` | Per plan and location: available, limited, sold out or hidden |
| Stock and capacity | `capacity_pools`, `plan_resource_requirements` | Units per location and resource (for example `vcpu`, `ram_gb`, `gpu:l40s`) that staff enter with an explicit confirmation, minus a held-back amount. Plans declare the units one instance uses. Usage is counted from live services |
| Enterprise pricing | `organization_price_overrides` | Contract price for one organisation, plan, cycle and currency, valid for a date window |
| Custom quotes | `quote_requests` | Requests from the website or the portal. Staff send a priced quote with terms and an expiry date. Customers accept or decline it in the portal |

## Pricing engine

`POST /api/v1/public/pricing/quote` (the web app calls it through `/api/pricing/quote`). It returns integer minor units.

1. **Plan checks.** Status and visibility. A quote-only or sold-out plan is reported as such.
2. **Location.** A location is required when the product needs one or the plan has locations. The location must be live and not sold out.
3. **Capacity.** For each resource the plan uses: free units = total − held back − units held by live services. Too few free units gives `capacity.insufficient`. If no pool is recorded for that location, the quote warns that our team confirms capacity before provisioning.
4. **Price.** A contract price comes first. Otherwise the price for the buyer's region, then the global price. The newest row in effect wins, so a promotional window overrides the regular price and the regular price returns when the window ends.
5. **Options and add-ons.** Each line is rounded to the minor unit once. A priced value with no price for the chosen cycle and currency is refused, never given free.
6. **Promotions.** Only the best non-stackable promotion applies. Stackable ones then apply to what remains. Discounts are spread over plan, add-on and setup parts in proportion. Rules that need the customer's history (new customers only, per-customer limits) are checked for signed-in organisations; for anonymous visitors the quote says they are confirmed at checkout.
7. **Tax.** Applied per tax class on the discounted amounts, inclusive or exclusive. With no billing country, or no rule for it, no tax line is added and the quote says so.
8. **Totals.** Due today, renewal, and the monthly equivalent. For hourly billing, the amount due today covers setup only.

Problems are returned in `issues` with stable codes, for example: `location.required`, `price.missing`, `option.price_missing`, `capacity.insufficient` and `promo.not_applicable`. When there are issues, `orderable` is false.

## Discovery

| Endpoint | What it does |
|---|---|
| `GET /public/products/{slug}` | Everything the wizard needs, including per-location availability, active automatic promotions and the countries the engine can price |
| `GET /public/catalog/search` | Text search (every term must match somewhere), product type, minimums on filterable attributes, maximum monthly price, location and sort. Returns facets for the chosen type |
| `GET /public/catalog/compare?plans=a,b[,c,d]` | Rows of comparable attributes, with the strongest value in each row marked, plus locations and price |
| `POST /public/catalog/recommend` | Rule-based. The cheapest plan that meets every stated need (unlimited meets any amount), with reasons and up to two alternatives. If nothing meets the needs, the closest plans with their gaps and a pointer to a custom quote |
| `POST /public/quote-requests` | Custom configuration or enterprise request (site key, honeypot, 20 per hour per IP) |

The website keeps its Phase 02 contract (`/public/categories…`). Specs now come from attributes flagged "shown on cards", locations come from `plan_locations`, and hidden or unlisted items stay out of listings.

## Admin

Permissions:

| Permission | Allows |
|---|---|
| `catalog.view` | Read |
| `catalog.manage` | Categories, products, plans, attributes, options, add-ons |
| `pricing.manage` | Prices, cycles, regions, tax rules, promotions, contract prices |
| `capacity.manage` | Plan locations, capacity needs, capacity pools |
| `quotes.manage` | Quote requests |

The new **Product manager** role has all five. Every change is audited.

Prices are effectively append-only. Setting a price closes the row in effect, and you cannot backdate it. Only a price that has not started yet can be deleted. A running offer can be ended early.

## What this phase does not claim

- **Capacity.** None is assumed. Production starts with no pools; staff record figures with an explicit confirmation, or a provider sync fills them in later (`source = provider`). The overview flags pools not confirmed in 30 days.
- **Demo data.** `DemoCatalogSeeder` (local and testing only) adds labelled demo attributes, options, add-ons, a demo VAT rule, demo promotions and demo pools. None of it is real pricing, tax advice or capacity.
- **Checkout.** Online checkout is the ordering phase. Until then, the wizard sends the priced configuration to sales as a quote request.

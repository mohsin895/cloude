"use client";
import * as React from "react";
import { Badge, Button, Card, Icon, Tabs, buttonVariants, cn, formatMinor } from "@nelsis/ui";
import type { BillingCycle, Plan } from "@/lib/api/types";
import { cycleLabel, cyclesOf, perMonth, priceFor, savingsVsMonthly } from "@/lib/pricing";
import { useCurrency, CurrencySwitch } from "./CurrencyProvider";

/* Plan cards for one category. All values come from the API; the visitor picks the billing
   cycle and currency on the client without refetching. */

export function PlanGrid({ plans, categoryName, quoteHref = "/contact?topic=sales" }: { plans: Plan[]; categoryName: string; quoteHref?: string }) {
  const { currency } = useCurrency();
  const cycles = cyclesOf(plans);
  const preferred: BillingCycle = cycles.includes("annual") ? "annual" : cycles[0] ?? "monthly";
  const [cycle, setCycle] = React.useState<BillingCycle>(preferred);

  return (
    <div className="flex flex-col gap-6">
      <div className="flex flex-wrap items-center justify-between gap-3">
        {cycles.length > 1 ? (
          <div role="radiogroup" aria-label="Billing cycle" className="inline-flex flex-wrap rounded-md bg-surface-sunken p-1">
            {cycles.map((c) => {
              const save = Math.max(...plans.map((p) => savingsVsMonthly(p, currency, c)));
              return (
                <button key={c} type="button" role="radio" aria-checked={cycle === c} onClick={() => setCycle(c)}
                  className={cn("type-label inline-flex h-8 items-center gap-2 rounded-sm px-3 transition-colors", cycle === c ? "bg-surface text-ink elevation-xs" : "text-ink-muted hover:text-ink")}>
                  {cycleLabel[c]}
                  {save > 0 ? <span className="rounded-full bg-success-soft px-1.5 text-[11px] font-semibold text-success">−{save}%</span> : null}
                </button>
              );
            })}
          </div>
        ) : <span />}
        <CurrencySwitch />
      </div>
      <ul className={cn("nc-rise grid gap-4", plans.length >= 4 ? "sm:grid-cols-2 xl:grid-cols-4" : plans.length === 2 ? "md:grid-cols-2 lg:max-w-[820px]" : "md:grid-cols-3")}>
        {plans.map((p) => <PlanCard key={p.id} plan={p} cycle={cycle} categoryName={categoryName} quoteHref={quoteHref} />)}
      </ul>
      <p className="type-body-sm text-ink-subtle">
        Prices in {currency === "BDT" ? "Bangladeshi taka" : "US dollars"}. Applicable taxes are calculated at checkout. Renewals are charged at the price shown for the cycle you choose.
      </p>
    </div>
  );
}

function PlanCard({ plan, cycle, categoryName, quoteHref }: { plan: Plan; cycle: BillingCycle; categoryName: string; quoteHref: string }) {
  const { currency } = useCurrency();
  const price = priceFor(plan, currency, cycle) ?? priceFor(plan, currency, "monthly");
  const quote = plan.availability === "quote" || plan.prices.length === 0;
  const soldOut = plan.availability === "sold_out";
  const titleId = `plan-${plan.id}`;
  return (
    <li className="nc-lift rounded-lg">
      <Card as="article" aria-labelledby={titleId} variant={plan.featured ? "featured" : "default"} className="h-full">
        <div className="flex items-start justify-between gap-3">
          <div className="flex flex-col gap-1">
            <span className="type-overline text-ink-subtle">{categoryName}</span>
            <h3 id={titleId} className="type-heading-md text-ink">{plan.name}</h3>
            {plan.tagline ? <p className="type-body-sm text-ink-muted">{plan.tagline}</p> : null}
          </div>
          {plan.featured ? <Badge tone="primary">Recommended</Badge> : plan.availability === "limited" ? <Badge tone="warning">Limited stock</Badge> : soldOut ? <Badge tone="danger">Sold out</Badge> : null}
        </div>

        <div className="mt-5 min-h-[72px]">
          {quote ? (
            <p className="font-display text-[26px] font-semibold leading-8 text-ink">Custom quote</p>
          ) : price ? (
            <>
              <p className="flex items-baseline gap-1.5">
                <span className="font-display text-[34px] font-semibold leading-10 tracking-[-0.02em] text-ink tabular-nums">{formatMinor(perMonth(price), currency, { decimals: currency === "BDT" ? 0 : 2 })}</span>
                <span className="type-body-sm text-ink-muted">/month</span>
              </p>
              <p className="type-body-sm text-ink-muted">
                {price.cycle === "monthly" ? "Billed monthly" : <>Billed {formatMinor(price.amount_minor, currency, { decimals: currency === "BDT" ? 0 : 2 })} {cycleLabel[price.cycle].toLowerCase()}</>}
                {price.regular_amount_minor ? <> · <s>{formatMinor(price.regular_amount_minor, currency, { decimals: 0 })}</s></> : null}
                {price.setup_fee_minor > 0 ? <> · setup {formatMinor(price.setup_fee_minor, currency, { decimals: 0 })}</> : null}
              </p>
            </>
          ) : (
            <p className="type-body-sm text-ink-muted">Not available in {currency}.</p>
          )}
        </div>

        <dl className="mt-5 grid grid-cols-2 gap-x-4 gap-y-3 border-y border-line py-4">
          {plan.specs.map((s) => (
            <div key={s.key} className="flex min-w-0 flex-col">
              <dt className="type-overline text-ink-subtle">{s.label}</dt>
              <dd className="type-body-md truncate font-medium text-ink">{s.value}{s.unit ? ` ${s.unit}` : ""}</dd>
            </div>
          ))}
        </dl>

        <ul className="mt-4 flex flex-1 flex-col gap-2">
          {plan.features.map((f) => (
            <li key={f} className="flex items-start gap-2 type-body-sm text-ink">
              <Icon name="check" size="sm" className="mt-0.5 text-success" />{f}
            </li>
          ))}
        </ul>

        <div className="mt-6">
          {quote ? (
            <a href={quoteHref} className={cn(buttonVariants({ variant: "secondary", fullWidth: true }))}>Request a quote</a>
          ) : soldOut ? (
            <Button variant="secondary" fullWidth disabled>Sold out</Button>
          ) : (
            <a href={`${plan.order_url}?cycle=${cycle}&currency=${currency}`} className={cn(buttonVariants({ variant: plan.featured ? "primary" : "secondary", fullWidth: true }))}>
              Order {plan.name}
            </a>
          )}
        </div>
      </Card>
    </li>
  );
}

/** Tabbed plan grids for several categories (home page server comparison). */
export function PlanTabs({ groups }: { groups: { id: string; label: string; categoryName: string; plans: Plan[] }[] }) {
  return (
    <Tabs
      label="Server types"
      variant="pill"
      items={groups.map((g) => ({ id: g.id, label: g.label, content: <PlanGrid plans={g.plans} categoryName={g.categoryName} /> }))}
    />
  );
}

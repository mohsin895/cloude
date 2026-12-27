import Link from "next/link";
import { Badge, formatMinor, type Currency } from "@nelsis/ui";
import type { CatalogPlan } from "@/lib/api/catalog";

export function minor(amount: number, currency: string): string {
  return currency === "BDT" || currency === "USD" ? formatMinor(amount, currency as Currency) : `${currency} ${(amount / 100).toFixed(2)}`;
}

const CYCLE: Record<string, string> = { monthly: "month", quarterly: "quarter", semiannual: "6 months", annual: "year", biennial: "2 years", triennial: "3 years" };

/** A plan card for search and recommendation results. Prices are the cheapest current price in the currency. */
export function PlanResultCard({ plan, currency, children, compareSlot }: { plan: CatalogPlan; currency: string; children?: React.ReactNode; compareSlot?: React.ReactNode }) {
  const orderUrl = `/order/${plan.product.slug}/${plan.slug}?currency=${currency}`;
  return (
    <article className="flex flex-col rounded-xl border border-line bg-surface p-5" aria-labelledby={`p-${plan.id}`}>
      <div className="mb-1 flex items-start justify-between gap-2">
        <div>
          <p className="type-body-sm text-ink-muted">{plan.product.name}</p>
          <h3 id={`p-${plan.id}`} className="type-heading-sm text-ink">{plan.name}</h3>
        </div>
        {plan.availability === "limited" ? <Badge tone="warning">Limited</Badge> : plan.availability === "quote" ? <Badge tone="info">Quote</Badge> : plan.featured ? <Badge tone="primary">Popular</Badge> : null}
      </div>
      {plan.tagline ? <p className="type-body-sm mb-3 text-ink-muted">{plan.tagline}</p> : null}
      <dl className="type-body-sm mb-4 grid grid-cols-2 gap-x-3 gap-y-1">
        {plan.attributes.filter((a) => a.highlight).slice(0, 4).map((a) => <div key={a.key}><dt className="text-ink-muted">{a.label}</dt><dd className="text-ink">{a.value}</dd></div>)}
      </dl>
      {children}
      <div className="mt-auto flex flex-wrap items-end justify-between gap-3 pt-3">
        <div>
          {plan.price ? (
            <>
              <p className="type-heading-sm tabular-nums text-ink">{minor(plan.price.amount_minor, currency)}<span className="type-body-sm text-ink-muted"> / {CYCLE[plan.price.cycle] ?? plan.price.cycle}</span></p>
              {plan.price.cycle !== "monthly" ? <p className="type-body-sm text-ink-muted">{minor(plan.price.monthly_equivalent_minor, currency)} / month equivalent</p> : null}
            </>
          ) : <p className="type-body-sm text-ink-muted">{plan.availability === "quote" ? "Priced on request" : `Not sold in ${currency}`}</p>}
        </div>
        <div className="flex items-center gap-3">
          {compareSlot}
          <Link href={orderUrl} className="type-label inline-flex h-9 items-center rounded-md bg-primary px-3 text-primary-ink hover:opacity-90">{plan.availability === "quote" ? "Request quote" : "Configure"}</Link>
        </div>
      </div>
    </article>
  );
}

export function CurrencyLinks({ base, current, query }: { base: string; current: string; query: Record<string, string> }) {
  return (
    <nav aria-label="Currency" className="flex gap-1 rounded-md border border-line p-0.5">
      {["BDT", "USD"].map((c) => {
        const p = new URLSearchParams({ ...query, currency: c });
        return <Link key={c} href={`${base}?${p}`} aria-current={c === current ? "page" : undefined} className="type-label rounded-sm px-2.5 py-1 text-ink-muted aria-[current=page]:bg-surface-sunken aria-[current=page]:text-ink">{c}</Link>;
      })}
    </nav>
  );
}

"use client";
import Link from "next/link";
import { Badge, Icon, buttonVariants, cn, formatMinor, type IconName } from "@nelsis/ui";
import type { Plan } from "@/lib/api/types";
import { perMonth, priceFor } from "@/lib/pricing";
import { useCurrency, CurrencySwitch } from "@/components/site/CurrencyProvider";

/** Pricing highlights: the plan each category marks as recommended, priced yearly where offered. */
export function FeaturedPlans({ items }: { items: { categoryName: string; href: string; icon: IconName; plan: Plan }[] }) {
  const { currency } = useCurrency();
  return (
    <div className="flex flex-col gap-5">
      <div className="flex justify-end"><CurrencySwitch /></div>
      <ul className="nc-rise grid gap-4 md:grid-cols-3">
        {items.map(({ categoryName, href, icon, plan }) => {
          const pr = priceFor(plan, currency, "annual") ?? priceFor(plan, currency, "monthly");
          return (
            <li key={plan.id} className="nc-lift flex flex-col rounded-xl border border-line bg-surface p-6 elevation-sm">
              <div className="flex items-center gap-3">
                <span className="inline-flex size-10 items-center justify-center rounded-md bg-primary-soft text-primary-soft-ink"><Icon name={icon} size="lg" /></span>
                <div className="flex flex-col"><span className="type-overline text-ink-subtle">{categoryName}</span><span className="type-heading-sm text-ink">{plan.name}</span></div>
                {plan.featured ? <Badge tone="primary" className="ml-auto">Recommended</Badge> : null}
              </div>
              <p className="mt-6 flex items-baseline gap-1">
                <span className="font-display text-[36px] font-semibold leading-10 tracking-[-0.02em] text-ink tabular-nums">{pr ? formatMinor(perMonth(pr), currency, { decimals: currency === "BDT" ? 0 : 2 }) : "—"}</span>
                <span className="type-body-sm text-ink-muted">/month</span>
              </p>
              <p className="type-body-sm text-ink-muted">{pr?.cycle === "annual" ? "Billed yearly" : "Billed monthly"}</p>
              <ul className="mt-5 flex flex-1 flex-col gap-2">
                {plan.specs.slice(0, 4).map((s) => <li key={s.key} className="flex items-center gap-2 type-body-sm text-ink"><Icon name="check" size="sm" className="text-success" />{s.label}: {s.value}{s.unit ? ` ${s.unit}` : ""}</li>)}
              </ul>
              <Link href={href} className={cn(buttonVariants({ variant: "secondary", fullWidth: true }), "mt-6")}>See {categoryName} plans</Link>
            </li>
          );
        })}
      </ul>
    </div>
  );
}

"use client";
import Link from "next/link";
import { Tilt3D } from "@nelsis/ui/motion";
import { Icon, formatMinor, type IconName } from "@nelsis/ui";
import type { Category } from "@/lib/api/types";
import { useCurrency } from "@/components/site/CurrencyProvider";

/* Service categories straight from the API: new categories added in the admin panel appear
   here automatically (they link to a product page when one exists). */
export function CategoryGrid({ categories, links }: { categories: Category[]; links: Record<string, { href: string; icon: IconName }> }) {
  const { currency } = useCurrency();
  return (
    <ul className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4 [perspective:1200px]">
      {categories.map((c) => {
        const link = links[c.slug];
        const start = c.starting_prices.find((p) => p.currency === currency);
        const inner = (
          <>
            <div className="flex items-center justify-between">
              <span className="inline-flex size-10 items-center justify-center rounded-md bg-primary-soft text-primary-soft-ink"><Icon name={link?.icon ?? "services"} size="lg" /></span>
              <Icon name="arrowUpRight" size="sm" className="text-ink-subtle transition-transform group-hover:-translate-y-0.5 group-hover:translate-x-0.5 group-hover:text-primary" />
            </div>
            <h3 className="type-heading-sm mt-4 text-ink">{c.name}</h3>
            <p className="type-body-sm mt-1 flex-1 text-ink-muted">{c.summary}</p>
            <p className="type-body-sm mt-4 text-ink-muted">
              {start ? <>From <span className="font-semibold text-ink tabular-nums">{formatMinor(start.amount_minor, currency, { decimals: currency === "BDT" ? 0 : 2 })}</span>/mo</> : c.plan_count === 0 ? "Quoted to your requirements" : " "}
            </p>
          </>
        );
        return (
          <Tilt3D as="li" key={c.slug} className="rounded-lg">
            {link ? (
              <Link href={link.href} className="group flex h-full flex-col rounded-lg border border-line bg-surface p-5 elevation-sm transition-[box-shadow,border-color,transform] duration-[var(--duration-base)] hover:-translate-y-0.5 hover:border-primary hover:elevation-md motion-reduce:hover:translate-y-0">{inner}</Link>
            ) : (
              <div className="flex h-full flex-col rounded-lg border border-line bg-surface p-5">{inner}</div>
            )}
          </Tilt3D>
        );
      })}
    </ul>
  );
}

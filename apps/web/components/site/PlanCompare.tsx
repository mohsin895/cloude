"use client";
import * as React from "react";
import { Tabs, formatMinor, cn, Icon } from "@nelsis/ui";
import type { BillingCycle, Plan } from "@/lib/api/types";
import { cycleLabel, cyclesOf, perMonth, priceFor } from "@/lib/pricing";
import { useCurrency, CurrencySwitch } from "./CurrencyProvider";

/* Side-by-side specification table. Rows are the union of spec keys across the plans,
   so whatever the API adds appears here without code changes. */

export interface CompareGroup { id: string; label: string; plans: Plan[]; href: string }

export function PlanCompare({ groups, locationNames }: { groups: CompareGroup[]; locationNames: Record<string, string> }) {
  return (
    <Tabs label="Product to compare" variant="pill" items={groups.map((g) => ({ id: g.id, label: g.label, content: <CompareTable group={g} locationNames={locationNames} /> }))} />
  );
}

function CompareTable({ group, locationNames }: { group: CompareGroup; locationNames: Record<string, string> }) {
  const { currency } = useCurrency();
  const cycles = cyclesOf(group.plans);
  const [cycle, setCycle] = React.useState<BillingCycle>(cycles.includes("monthly") ? "monthly" : cycles[0] ?? "monthly");
  const rows = React.useMemo(() => {
    const seen = new Map<string, string>();
    group.plans.forEach((p) => p.specs.forEach((s) => { if (!seen.has(s.key)) seen.set(s.key, s.label); }));
    return [...seen.entries()];
  }, [group.plans]);
  const features = React.useMemo(() => [...new Set(group.plans.flatMap((p) => p.features))], [group.plans]);

  if (group.plans.length === 0) return <p className="type-body-md text-ink-muted">No plans are listed for this product right now.</p>;

  return (
    <div className="flex flex-col gap-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <label className="flex items-center gap-2 type-label text-ink-muted">
          Billing cycle
          <select value={cycle} onChange={(e) => setCycle(e.target.value as BillingCycle)} className="h-8 rounded-sm border border-line-strong bg-surface px-2 text-ink">
            {cycles.map((c) => <option key={c} value={c}>{cycleLabel[c]}</option>)}
          </select>
        </label>
        <CurrencySwitch />
      </div>
      <div className="overflow-x-auto rounded-lg border border-line bg-surface">
        <table className="w-full min-w-[640px] border-collapse type-body-sm">
          <caption className="sr-only">{group.label} plan comparison, prices per month in {currency}, billed {cycleLabel[cycle].toLowerCase()}</caption>
          <thead className="bg-surface-sunken">
            <tr>
              <th scope="col" className="sticky left-0 z-[1] w-44 bg-surface-sunken px-4 py-3 text-left type-overline text-ink-muted">Plan</th>
              {group.plans.map((p) => (
                <th key={p.id} scope="col" className={cn("px-4 py-3 text-left", p.featured && "bg-primary-soft")}>
                  <span className="type-heading-sm text-ink">{p.name}</span>
                  {p.featured ? <span className="block type-body-sm font-normal text-primary-soft-ink">Recommended</span> : null}
                </th>
              ))}
            </tr>
          </thead>
          <tbody>
            <tr className="border-t border-line">
              <th scope="row" className="sticky left-0 bg-surface px-4 py-3 text-left font-medium text-ink-muted">Price / month</th>
              {group.plans.map((p) => {
                const pr = priceFor(p, currency, cycle);
                return <td key={p.id} className="px-4 py-3 font-display text-[18px] font-semibold text-ink tabular-nums">{pr ? formatMinor(perMonth(pr), currency, { decimals: currency === "BDT" ? 0 : 2 }) : p.prices.length ? "—" : "Quote"}</td>;
              })}
            </tr>
            {rows.map(([key, label]) => (
              <tr key={key} className="border-t border-line">
                <th scope="row" className="sticky left-0 bg-surface px-4 py-3 text-left font-medium text-ink-muted">{label}</th>
                {group.plans.map((p) => {
                  const s = p.specs.find((x) => x.key === key);
                  return <td key={p.id} className="px-4 py-3 text-ink">{s ? `${s.value}${s.unit ? ` ${s.unit}` : ""}` : "—"}</td>;
                })}
              </tr>
            ))}
            {features.map((f) => (
              <tr key={f} className="border-t border-line">
                <th scope="row" className="sticky left-0 bg-surface px-4 py-3 text-left font-medium text-ink-muted">{f}</th>
                {group.plans.map((p) => (
                  <td key={p.id} className="px-4 py-3">
                    {p.features.includes(f) ? <><Icon name="check" size="sm" className="text-success" /><span className="sr-only">Included</span></> : <span className="text-ink-subtle" aria-label="Not included">—</span>}
                  </td>
                ))}
              </tr>
            ))}
            <tr className="border-t border-line">
              <th scope="row" className="sticky left-0 bg-surface px-4 py-3 text-left font-medium text-ink-muted">Locations</th>
              {group.plans.map((p) => <td key={p.id} className="px-4 py-3 text-ink">{p.locations.map((c) => locationNames[c] ?? c.toUpperCase()).join(", ") || "—"}</td>)}
            </tr>
          </tbody>
        </table>
      </div>
      <a href={group.href} className="type-label self-start text-primary underline-offset-4 hover:underline">See {group.label} plans and order →</a>
    </div>
  );
}

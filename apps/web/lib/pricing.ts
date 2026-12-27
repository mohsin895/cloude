import type { BillingCycle, CurrencyCode, Plan, PlanPrice } from "./api/types";

export const cycleLabel: Record<BillingCycle, string> = {
  hourly: "Hourly", monthly: "Monthly", quarterly: "Quarterly", semiannual: "6 months", annual: "Yearly", biennial: "2 years", triennial: "3 years",
};
export const cycleMonths: Record<BillingCycle, number> = { hourly: 0, monthly: 1, quarterly: 3, semiannual: 6, annual: 12, biennial: 24, triennial: 36 };
const ORDER: BillingCycle[] = ["hourly", "monthly", "quarterly", "semiannual", "annual", "biennial", "triennial"];

export function cyclesOf(plans: Plan[]): BillingCycle[] {
  const set = new Set(plans.flatMap((p) => p.prices.map((x) => x.cycle)));
  return ORDER.filter((c) => set.has(c));
}

export function priceFor(plan: Plan, currency: CurrencyCode, cycle: BillingCycle): PlanPrice | null {
  return plan.prices.find((p) => p.currency === currency && p.cycle === cycle) ?? null;
}

/** Monthly equivalent in minor units, for "per month" display on longer cycles. */
export function perMonth(price: PlanPrice): number {
  const m = cycleMonths[price.cycle];
  return m > 0 ? Math.round(price.amount_minor / m) : price.amount_minor;
}

/** Savings of a cycle versus paying monthly, as a whole percentage (0 if none). */
export function savingsVsMonthly(plan: Plan, currency: CurrencyCode, cycle: BillingCycle): number {
  const monthly = priceFor(plan, currency, "monthly");
  const target = priceFor(plan, currency, cycle);
  if (!monthly || !target || cycleMonths[cycle] <= 1) return 0;
  const full = monthly.amount_minor * cycleMonths[cycle];
  return Math.max(0, Math.round((1 - target.amount_minor / full) * 100));
}

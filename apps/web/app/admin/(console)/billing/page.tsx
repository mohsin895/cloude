import type { Metadata } from "next";
import Link from "next/link";
import { Badge, Icon, StatCard } from "@nelsis/ui";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { FinanceNav } from "@/components/admin/FinanceNav";
import { BarChart } from "@/components/portal/Charts";
import { Table } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import { AGING_LABEL, decToMinor, type Analytics, type Integrity } from "@/lib/billing/types";
import { monthLabel } from "@/lib/portal/charts";
import { money } from "@/lib/portal/format";

export const metadata: Metadata = { title: "Finance" };
export const dynamic = "force-dynamic";

export default async function FinanceOverview({ searchParams }: { searchParams: Promise<{ months?: string }> }) {
  const me = await requireStaff("billing.view");
  const can = (p: string) => me.permissions.includes(p);
  const months = ["6", "12", "24"].includes((await searchParams).months ?? "") ? Number((await searchParams).months) : 12;
  const [an, integ] = await Promise.all([
    can("analytics.view") ? backend<Analytics>(`/staff/billing/analytics?months=${months}`, { auth: "staff" }) : null,
    can("payments.view") ? backend<Integrity>("/staff/billing/reconciliation/integrity", { auth: "staff" }) : null,
  ]);
  const a = an?.ok ? an.data : null;
  const rc = a?.reporting_currency ?? "BDT";
  const point = (k: "revenue_reporting" | "collected_reporting" | "invoiced_reporting") => (a?.months ?? []).map((m) => ({ ...monthLabel(m.month), value: decToMinor(m[k]) }));

  return (
    <>
      <PageHeader title="Finance" description={`Recognised revenue comes from the ledger; amounts in other currencies are converted to ${rc} at the latest recorded rate. Months follow the billing timezone${a ? ` (${a.timezone})` : ""}.`} />
      <FinanceNav active="/admin/billing" permissions={me.permissions} />
      {an && !an.ok ? <p className="mb-6 text-danger">{an.problem.detail}</p> : null}
      {a ? (
        <>
          <div className="mb-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <StatCard label="MRR" value={money(decToMinor(a.mrr_reporting), rc)} hint={Object.entries(a.mrr).map(([c, v]) => `${c} ${Number(v).toFixed(2)}`).join(" · ") || "No active subscriptions"} icon={<Icon name="billing" />} />
            <StatCard label="ARR" value={money(decToMinor(a.arr_reporting), rc)} hint="MRR × 12" icon={<Icon name="activity" />} />
            <StatCard label="Active subscriptions" value={String(a.active_subscriptions)} hint={`Churn this month ${a.churn.rate_percent}% (${a.churn.cancelled_this_month} of ${a.churn.active_at_month_start})`} icon={<Icon name="services" />} />
            <StatCard label="Customer balances held" value={Object.entries(a.wallet_liability).map(([c, v]) => money(decToMinor(v), c)).join(" · ") || money(0, rc)} hint="Wallet credit owed to customers" icon={<Icon name="wallet" />} />
          </div>
          {a.unconverted_currencies.length ? <p className="type-body-sm mb-4 text-warning">No exchange rate to {rc} for {a.unconverted_currencies.join(", ")}: those amounts are left out of converted totals. <Link href="/admin/billing/settings" className="underline">Add a rate</Link>.</p> : null}
          <p className="type-body-sm mb-3 text-ink-muted">Range: {[6, 12, 24].map((n) => <Link key={n} href={`/admin/billing?months=${n}`} className={`ml-2 ${n === months ? "font-semibold text-ink" : "underline"}`}>{n} months</Link>)}</p>
          <div className="mb-6 grid gap-6 lg:grid-cols-2">
            <BarChart title={`Recognised revenue (${rc})`} caption="Revenue accounts net of discounts and credits, from posted ledger entries." points={point("revenue_reporting")} format={{ kind: "money", currency: rc }} labelHead="Month" />
            <BarChart title={`Cash collected (${rc})`} caption="Verified payments received, including account top-ups." points={point("collected_reporting")} format={{ kind: "money", currency: rc }} labelHead="Month" />
          </div>
          <div className="grid gap-6 lg:grid-cols-2">
            <Section title="Receivables aging" description="Open invoices by days past due.">
              <Table caption="Receivables aging" head={["Currency", ...Object.values(AGING_LABEL)]} empty={Object.keys(a.aging).length ? undefined : "Nothing outstanding."}>
                {Object.entries(a.aging).map(([cur, b]) => <tr key={cur}><td>{cur}</td>{Object.keys(AGING_LABEL).map((k) => <td key={k} className="tabular-nums">{b[k] ? money(decToMinor(b[k]), cur) : "—"}</td>)}</tr>)}
              </Table>
            </Section>
            <Section title="Revenue by account" description="Last 12 months, from the ledger.">
              <Table caption="Revenue by account" head={["Account", "Currency", "Net"]} empty={a.revenue_by_account.length ? undefined : "No revenue posted yet."}>
                {a.revenue_by_account.map((r) => <tr key={`${r.code}-${r.currency}`}><td>{r.code} {r.name}</td><td>{r.currency}</td><td className="tabular-nums">{money(decToMinor(r.amount), r.currency)}</td></tr>)}
              </Table>
            </Section>
          </div>
        </>
      ) : !can("analytics.view") ? <p className="type-body-sm mb-6 text-ink-muted">Revenue analytics need the analytics permission.</p> : null}

      {integ?.ok ? (
        <Section title="Books integrity" description={`Checked ${formatDateTime(integ.data.generated_at)}. The ledger is append-only; corrections are reversing entries and credit notes.`}
          action={integ.data.ok ? <Badge tone="success" dot>All checks pass</Badge> : <Badge tone="danger" dot>Needs attention</Badge>}>
          <ul className="flex flex-col gap-2" data-testid="integrity">
            {integ.data.checks.map((c) => (
              <li key={c.key} className="type-body-sm flex flex-wrap items-start gap-2"><Badge tone={c.ok ? "success" : "danger"}>{c.ok ? "OK" : "Fail"}</Badge><span className="text-ink">{c.label}</span><span className="text-ink-muted">— {c.detail}</span></li>
            ))}
          </ul>
        </Section>
      ) : null}
    </>
  );
}

import type { Metadata } from "next";
import Link from "next/link";
import { Icon, StatCard } from "@nelsis/ui";
import { Notice } from "@/components/auth/Notice";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { BarChart } from "@/components/portal/Charts";
import { Denied, Status, Table, Unavailable } from "@/components/portal/Bits";
import { formatDate } from "@/lib/auth/format";
import { monthLabel } from "@/lib/portal/charts";
import { CYCLE_LABEL, money } from "@/lib/portal/format";
import { getActiveOrg, portal } from "@/lib/portal/org";
import type { BillingSummary, Spending } from "@/lib/portal/types";

export const metadata: Metadata = { title: "Billing" };

export default async function BillingPage({ searchParams }: { searchParams: Promise<{ months?: string }> }) {
  const active = await getActiveOrg();
  if (!active) return null;
  if (!active.can("billing.view")) return <><PageHeader title="Billing" /><Denied what="billing" /></>;
  const months = ["6", "12", "24"].includes((await searchParams).months ?? "") ? Number((await searchParams).months) : 12;
  const [sum, spend] = await Promise.all([portal<BillingSummary>(active.org.id, "billing/summary"), portal<Spending>(active.org.id, "billing/spending", { query: { months } })]);
  if (!sum.ok) return <><PageHeader title="Billing" /><Unavailable detail={sum.problem.detail} /></>;
  const s = sum.data;
  const cur = active.org.default_currency;

  return (
    <>
      <PageHeader title="Billing overview" description="Balances, upcoming renewals and spending for this organisation." />
      {s.payment_methods.length === 0 ? <Notice tone="info" className="mb-6">Online card and mobile-wallet payments are not connected yet. To pay an invoice, use the bank details on the invoice or contact billing support; payments are recorded against your invoices once verified.</Notice> : null}
      <div className="mb-8 grid gap-4 sm:grid-cols-3">
        <StatCard label="Outstanding" value={s.outstanding.length ? s.outstanding.map((o) => money(o.amount_minor, o.currency)).join(" + ") : money(0, cur)} hint={s.overdue_count ? `${s.overdue_count} overdue invoice${s.overdue_count === 1 ? "" : "s"}` : "Nothing overdue"} deltaTone={s.overdue_count ? "bad" : "neutral"} icon={<Icon name="billing" />} />
        <StatCard label="Wallet balance" value={s.wallets.length ? s.wallets.map((w) => money(w.balance_minor, w.currency)).join(" · ") : money(0, cur)} hint="Applied to invoices" icon={<Icon name="wallet" />} />
        <StatCard label="Next renewal" value={s.next_renewals[0] ? formatDate(s.next_renewals[0].next_due_at) : "—"} hint={s.next_renewals[0] ? `${s.next_renewals[0].name} · ${money(s.next_renewals[0].amount_minor, s.next_renewals[0].currency)}` : "No renewals scheduled"} icon={<Icon name="activity" />} />
      </div>
      {spend.ok && spend.data.series.length ? (
        <Section title="Spending analytics" action={<nav aria-label="Period" className="flex gap-1 rounded-md border border-line p-0.5">{[6, 12, 24].map((m) => <Link key={m} href={`/account/billing?months=${m}`} aria-current={m === months ? "page" : undefined} className="type-label rounded-sm px-2.5 py-1 text-ink-muted aria-[current=page]:bg-surface-sunken aria-[current=page]:text-ink">{m} months</Link>)}</nav>}>
          <div className="flex flex-col gap-8">
            {spend.data.series.map((ser) => <BarChart key={ser.currency} title={`Payments per month (${ser.currency})`} points={ser.points.map((p) => ({ ...monthLabel(p.month), value: p.amount_minor }))} format={{ kind: "money", currency: ser.currency }} labelHead="Month" />)}
          </div>
        </Section>
      ) : null}
      <div className="grid gap-x-6 lg:grid-cols-2">
        <Section title="Unpaid invoices" action={<Link href="/account/billing/invoices?status=open" className="type-label text-primary hover:underline">View all</Link>}>
          {s.upcoming.length ? (
            <ul className="divide-y divide-line">{s.upcoming.map((i) => <li key={i.id} className="flex items-center justify-between gap-3 py-3"><div><Link href={`/account/billing/invoices/${i.id}`} className="type-label text-ink hover:underline">{i.number}</Link><p className="type-body-sm text-ink-muted">Due {formatDate(i.due_at)}</p></div><div className="flex items-center gap-2"><span className="type-label tabular-nums">{money(i.balance_minor, i.currency)}</span><Status value={i.status} /></div></li>)}</ul>
          ) : <p className="type-body-md text-ink-muted">All invoices are paid.</p>}
        </Section>
        <Section title="Upcoming renewals" action={<Link href="/account/billing/subscriptions" className="type-label text-primary hover:underline">Subscriptions</Link>}>
          {s.next_renewals.length ? (
            <Table caption="Upcoming renewals" head={["Service", "Date", "Amount"]}>
              {s.next_renewals.map((r) => <tr key={r.subscription_id}><td><Link href={`/account/service/${r.service_id}`} className="hover:underline">{r.name}</Link></td><td className="whitespace-nowrap">{formatDate(r.next_due_at)}</td><td className="whitespace-nowrap tabular-nums">{money(r.amount_minor, r.currency)} <span className="text-ink-muted">· {CYCLE_LABEL[r.cycle] ?? r.cycle}</span></td></tr>)}
            </Table>
          ) : <p className="type-body-md text-ink-muted">No renewals scheduled.</p>}
        </Section>
      </div>
    </>
  );
}

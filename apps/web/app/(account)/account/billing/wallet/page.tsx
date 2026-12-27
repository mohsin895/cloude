import type { Metadata } from "next";
import { EmptyState, Icon, StatCard } from "@nelsis/ui";
import { Notice } from "@/components/auth/Notice";
import { PageHeader } from "@/components/auth/PageHeader";
import { Section } from "@/components/auth/PageHeader";
import { AddFundsForm } from "@/components/billing/PortalBilling";
import { Denied, Pager, Table, Toolbar, Unavailable } from "@/components/portal/Bits";
import type { PayMethod } from "@/lib/billing/types";
import { formatDateTime } from "@/lib/auth/format";
import { money } from "@/lib/portal/format";
import { getActiveOrg, params, portal } from "@/lib/portal/org";
import type { Pagination, WalletBalance, WalletEntry } from "@/lib/portal/types";

export const metadata: Metadata = { title: "Wallet" };
const BASE = "/account/billing/wallet";

export default async function WalletPage({ searchParams }: { searchParams: Promise<Record<string, string | string[] | undefined>> }) {
  const active = await getActiveOrg();
  if (!active) return null;
  if (!active.can("billing.view")) return <><PageHeader title="Wallet" /><Denied what="the wallet" /></>;
  const current = params(await searchParams, ["currency", "from", "to", "page"]);
  const res = await portal<WalletEntry[]>(active.org.id, "billing/wallet", { query: { ...current, per_page: 25 } });
  if (!res.ok) return <><PageHeader title="Wallet" /><Unavailable detail={res.problem.detail} /></>;
  const wallets = (res.meta.wallets ?? []) as WalletBalance[];
  const deposit = (res.meta.deposit ?? {}) as Record<string, { methods: PayMethod[]; limits: [number, number] | null }>;
  const currencies = Object.keys(deposit).filter((c) => deposit[c]!.methods.length);
  const limits = Object.fromEntries(Object.entries(deposit).filter(([, d]) => d.limits).map(([c, d]) => [c, d.limits as [number, number]]));
  return (
    <>
      <PageHeader title="Wallet" description="Prepaid credit held for this organisation. Every movement is recorded in a double-entry ledger." />
      {currencies.length === 0 ? <Notice tone="info" className="mb-6">Online top-ups become available once a payment method is connected. Until then, contact billing support to add credit by bank transfer.</Notice> : null}
      <div className="mb-8 grid gap-4 sm:grid-cols-3">
        {wallets.length ? wallets.map((w) => <StatCard key={w.currency} label={`${w.currency} balance`} value={money(w.balance_minor, w.currency)} hint={w.status === "frozen" ? "Frozen — contact support" : "Available"} icon={<Icon name="wallet" />} />)
          : <StatCard label="Balance" value={money(0, active.org.default_currency)} hint="No wallet yet" icon={<Icon name="wallet" />} />}
      </div>
      {currencies.length && res.meta.can_manage ? (
        <Section title="Add funds" description="Credit in your balance pays renewals and usage invoices automatically (you can switch that off in billing settings).">
          <AddFundsForm currencies={currencies} methods={deposit[currencies[0]!]!.methods} limits={limits} />
        </Section>
      ) : null}
      <Toolbar base={BASE} current={current} exportResource="wallet" filters={wallets.length > 1 ? [{ name: "currency", label: "Currency", options: wallets.map((w) => ({ value: w.currency, label: w.currency })) }] : []} />
      <Table caption="Wallet transactions" head={["Date", "Description", "Amount"]} empty={<EmptyState icon={<Icon name="wallet" />} title="No wallet activity yet" />}>
        {res.data.map((e) => (
          <tr key={e.id}><td className="whitespace-nowrap">{formatDateTime(e.at)}</td><td>{e.description}</td><td className={`whitespace-nowrap tabular-nums ${e.amount_minor < 0 ? "text-ink" : "text-success"}`}>{e.amount_minor > 0 ? "+" : ""}{money(e.amount_minor, e.currency)}</td></tr>
        ))}
      </Table>
      <Pager base={BASE} current={current} pagination={res.meta.pagination as Pagination | undefined} />
    </>
  );
}

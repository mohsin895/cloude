import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";
import { buttonVariants, Icon, StatCard } from "@nelsis/ui";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { ActionButton, EntityForm } from "@/components/admin/EntityForm";
import { FinanceNav } from "@/components/admin/FinanceNav";
import { Back, Table } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import { money } from "@/lib/portal/format";

export const metadata: Metadata = { title: "Customer account" };
export const dynamic = "force-dynamic";

type W = {
  organization: { id: string; name: string; auto_pay_from_wallet: boolean };
  wallets: { id: string; currency: string; status: string; balance_minor: number }[];
  transactions: { id: string; type: string; description: string | null; at: string; currency: string; amount_minor: number; reversible: boolean }[];
};

export default async function CustomerAccount({ params }: { params: Promise<{ org: string }> }) {
  const me = await requireStaff("billing.view");
  const { org } = await params;
  const res = await backend<W>(`/staff/billing/wallets/${encodeURIComponent(org)}`, { auth: "staff" });
  if (!res.ok) { if (res.status === 404) notFound(); return <p className="text-danger">{res.problem.detail}</p>; }
  const w = res.data;
  const adjust = me.permissions.includes("wallets.adjust");
  return (
    <>
      <Back href="/admin/billing/invoices" label="Invoices" />
      <PageHeader title={w.organization.name} description={`Account credit and its ledger. Auto-pay from balance is ${w.organization.auto_pay_from_wallet ? "on" : "off"}.`}
        action={me.permissions.includes("billing.manage") ? <Link href={`/admin/billing/invoices/new?organization=${w.organization.id}&q=${encodeURIComponent(w.organization.name)}`} className={buttonVariants({ size: "sm", variant: "secondary" })}>New invoice</Link> : null} />
      <FinanceNav active="/admin/billing/invoices" permissions={me.permissions} />
      <div className="mb-6 grid gap-4 sm:grid-cols-3">
        {w.wallets.length ? w.wallets.map((x) => <StatCard key={x.id} label={`${x.currency} balance`} value={money(x.balance_minor, x.currency)} hint={x.status} icon={<Icon name="wallet" />} />) : <p className="type-body-sm text-ink-muted">No balance yet.</p>}
      </div>
      {adjust ? (
        <Section title="Give credit" description="Goodwill or service credit. Posted to the ledger as a discount; it can be reversed while unspent.">
          <EntityForm area="billing" idempotent path={`wallets/${w.organization.id}/credits`} method="POST" submitLabel="Add credit" resetOnSave initial={{ currency: "BDT" }} fields={[
            { name: "currency", label: "Currency", type: "select", options: [{ value: "BDT", label: "BDT" }, { value: "USD", label: "USD" }], width: "third" },
            { name: "amount_minor", label: "Amount", type: "minor", required: true, width: "third" },
            { name: "reason", label: "Reason", type: "text", required: true, width: "full" }]} />
        </Section>
      ) : null}
      <Section title="Ledger movements">
        <Table caption="Balance movements" head={["Date", "Type", "Description", "Amount", ""]} empty={w.transactions.length ? undefined : "No movements."}>
          {w.transactions.map((t) => (
            <tr key={t.id}><td className="whitespace-nowrap">{formatDateTime(t.at)}</td><td>{t.type}</td><td>{t.description}</td>
              <td className={`tabular-nums ${t.amount_minor > 0 ? "text-success" : ""}`}>{t.amount_minor > 0 ? "+" : ""}{money(t.amount_minor, t.currency)}</td>
              <td>{adjust && t.reversible ? <ActionButton area="billing" path={`wallets/${w.organization.id}/credits/${t.id}/reverse`} body={{ reason: "Reversed from the customer account page" }} label="Reverse" confirm="Reverse this credit? A reversing entry is posted; it fails if the credit has been spent." /> : null}</td></tr>
          ))}
        </Table>
      </Section>
    </>
  );
}

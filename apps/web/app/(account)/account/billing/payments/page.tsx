import type { Metadata } from "next";
import Link from "next/link";
import { EmptyState, Icon } from "@nelsis/ui";
import { PageHeader } from "@/components/auth/PageHeader";
import { Denied, Pager, SortHeader, Status, Table, Toolbar, Unavailable } from "@/components/portal/Bits";
import { formatDateTime } from "@/lib/auth/format";
import { money } from "@/lib/portal/format";
import { getActiveOrg, params, portal } from "@/lib/portal/org";
import type { Pagination, PaymentRow } from "@/lib/portal/types";

export const metadata: Metadata = { title: "Payments" };
const BASE = "/account/billing/payments";

export default async function PaymentsPage({ searchParams }: { searchParams: Promise<Record<string, string | string[] | undefined>> }) {
  const active = await getActiveOrg();
  if (!active) return null;
  if (!active.can("billing.view")) return <><PageHeader title="Payments" /><Denied what="payments" /></>;
  const current = params(await searchParams, ["search", "status", "from", "to", "sort", "page"]);
  const res = await portal<PaymentRow[]>(active.org.id, "billing/payments", { query: { ...current, per_page: 25 } });
  if (!res.ok) return <><PageHeader title="Payments" /><Unavailable detail={res.problem.detail} /></>;
  const s = (label: string, field: string) => <SortHeader label={label} field={field} base={BASE} current={current} />;
  return (
    <>
      <PageHeader title="Payments" description="Payments received and how they were applied to invoices. A payment counts only once it has been verified with the bank or gateway." />
      <Toolbar base={BASE} current={current} search="Reference" exportResource="payments" filters={[{ name: "status", label: "Status", options: ["succeeded", "pending", "failed", "cancelled", "refunded", "partially_refunded"].map((v) => ({ value: v, label: v[0]!.toUpperCase() + v.slice(1).replace(/_/g, " ") })) }]} />
      <Table caption="Payments" head={[s("Date", "created_at"), "Status", "Method", "Reference", "Invoices", s("Amount", "amount")]} empty={<EmptyState icon={<Icon name="payment" />} title="No payments found" />}>
        {res.data.map((p) => (
          <tr key={p.id}>
            <td className="whitespace-nowrap">{formatDateTime(p.verified_at ?? p.created_at)}</td>
            <td><Status value={p.status} />{p.failure_reason ? <span className="type-body-sm block text-ink-muted">{p.failure_reason}</span> : null}</td>
            <td>{(p.method ?? p.gateway).replace(/_/g, " ").replace(/^./, (c) => c.toUpperCase())}</td>
            <td className="type-mono-sm">{p.reference ?? "—"}</td>
            <td>{Object.entries(p.invoices).map(([id, n]) => <Link key={id} href={`/account/billing/invoices/${id}`} className="mr-2 text-primary hover:underline">{n}</Link>)}</td>
            <td className="whitespace-nowrap tabular-nums">{money(p.amount_minor, p.currency)}</td>
          </tr>
        ))}
      </Table>
      <Pager base={BASE} current={current} pagination={res.meta.pagination as Pagination | undefined} />
    </>
  );
}

import type { Metadata } from "next";
import Link from "next/link";
import { EmptyState, Icon } from "@nelsis/ui";
import { PageHeader } from "@/components/auth/PageHeader";
import { Denied, Pager, SortHeader, Status, Table, Toolbar, Unavailable } from "@/components/portal/Bits";
import { formatDate } from "@/lib/auth/format";
import { money } from "@/lib/portal/format";
import { getActiveOrg, params, portal } from "@/lib/portal/org";
import type { InvoiceRow, Pagination } from "@/lib/portal/types";

export const metadata: Metadata = { title: "Invoices" };
const BASE = "/account/billing/invoices";

export default async function InvoicesPage({ searchParams }: { searchParams: Promise<Record<string, string | string[] | undefined>> }) {
  const active = await getActiveOrg();
  if (!active) return null;
  if (!active.can("billing.view")) return <><PageHeader title="Invoices" /><Denied what="invoices" /></>;
  const current = params(await searchParams, ["search", "status", "from", "to", "sort", "page"]);
  const res = await portal<InvoiceRow[]>(active.org.id, "billing/invoices", { query: { ...current, per_page: 25 } });
  if (!res.ok) return <><PageHeader title="Invoices" /><Unavailable detail={res.problem.detail} /></>;
  const s = (label: string, field: string) => <SortHeader label={label} field={field} base={BASE} current={current} />;
  return (
    <>
      <PageHeader title="Invoices" description="Every invoice issued to this organisation. Open one to see its lines, payments and a printable copy." />
      <Toolbar base={BASE} current={current} search="Invoice number" exportResource="invoices" filters={[{ name: "status", label: "Status", options: [["open", "Unpaid (all)"], ["overdue", "Overdue"], ["paid", "Paid"], ["partially_paid", "Partly paid"], ["void", "Void"], ["refunded", "Refunded"]].map(([value, label]) => ({ value: value!, label: label! })) }]} />
      <Table caption="Invoices" head={[s("Number", "number"), "Status", s("Issued", "issued_at"), s("Due", "due_at"), s("Total", "total"), "Balance"]}
        empty={<EmptyState icon={<Icon name="receipt" />} title="No invoices found" description="Invoices appear here when they are issued." />}>
        {res.data.map((i) => (
          <tr key={i.id}>
            <td className="whitespace-nowrap"><Link href={`${BASE}/${i.id}`} className="type-label text-ink hover:underline">{i.number}</Link></td>
            <td><Status value={i.status} /></td>
            <td className="whitespace-nowrap">{formatDate(i.issued_at)}</td>
            <td className="whitespace-nowrap">{formatDate(i.due_at)}</td>
            <td className="whitespace-nowrap tabular-nums">{money(i.total_minor, i.currency)}</td>
            <td className="whitespace-nowrap tabular-nums">{i.balance_minor > 0 ? money(i.balance_minor, i.currency) : "—"}</td>
          </tr>
        ))}
      </Table>
      <Pager base={BASE} current={current} pagination={res.meta.pagination as Pagination | undefined} />
    </>
  );
}

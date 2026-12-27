import type { Metadata } from "next";
import Link from "next/link";
import { EmptyState, Icon } from "@nelsis/ui";
import { PageHeader } from "@/components/auth/PageHeader";
import { Denied, Status, Table, Unavailable } from "@/components/portal/Bits";
import { formatDate } from "@/lib/auth/format";
import { amt } from "@/lib/mgmt/format";
import { getActiveOrg, portal } from "@/lib/portal/org";

export const metadata: Metadata = { title: "Quotations" };
type Row = { id: string; number: string; title: string; status: string; currency: string; total: string; valid_until: string | null; sent_at: string | null };

export default async function Quotations() {
  const active = await getActiveOrg();
  if (!active) return null;
  if (!active.can("billing.view")) return <><PageHeader title="Quotations" /><Denied what="quotations" /></>;
  const res = await portal<Row[]>(active.org.id, "quotations");
  if (!res.ok) return <><PageHeader title="Quotations" /><Unavailable detail={res.problem.detail} /></>;
  return (
    <>
      <PageHeader title="Quotations" description="Priced offers our team prepared for your organisation. Accepting one tells us to invoice it; nothing is charged by accepting." />
      <Table caption="Quotations" head={["Quotation", "Status", "Total", "Valid until", "Sent"]} empty={<EmptyState icon={<Icon name="document" />} title="No quotations" description="When our team sends you a quotation it appears here." />}>
        {res.data.map((q) => (
          <tr key={q.id}><td><Link href={`/account/quotations/${q.id}`} className="type-label text-ink hover:underline">{q.title}</Link><span className="type-body-sm block text-ink-muted">{q.number}</span></td>
            <td><Status value={q.status} /></td><td className="whitespace-nowrap tabular-nums">{amt(q.total, q.currency)}</td><td className="whitespace-nowrap">{q.valid_until ? formatDate(q.valid_until) : "—"}</td><td className="whitespace-nowrap">{q.sent_at ? formatDate(q.sent_at) : "—"}</td></tr>
        ))}
      </Table>
    </>
  );
}

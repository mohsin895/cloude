import type { Metadata } from "next";
import Link from "next/link";
import { buttonVariants } from "@nelsis/ui";
import { PageHeader } from "@/components/auth/PageHeader";
import { Pager, SortHeader, Status, Table, Unavailable } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDate } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import { amt } from "@/lib/mgmt/format";
import type { Pagination } from "@/lib/mgmt/types";

export const metadata: Metadata = { title: "Custom quotations" };
export const dynamic = "force-dynamic";
const STATUSES = ["draft", "pending_approval", "sent", "accepted", "declined", "expired", "invoiced", "cancelled"];
type Row = { id: string; number: string; title: string; status: string; currency: string; total: string; valid_until: string | null; sent_at: string | null; created_at: string; organization: string; organization_id: string };

export default async function Quotations({ searchParams }: { searchParams: Promise<Record<string, string>> }) {
  await requireStaff("quotes.manage");
  const q = await searchParams;
  const query = new URLSearchParams(Object.entries({ page: q.page, status: q.status, q: q.q, sort: q.sort }).filter((e): e is [string, string] => Boolean(e[1])));
  const r = await backend<Row[]>(`/staff/mgmt/quotations?${query}`, { auth: "staff" });
  if (!r.ok) return <Unavailable detail={r.problem.detail} />;
  return (
    <>
      <PageHeader title="Custom quotations" description="Priced offers for a customer. Large ones wait for a second person’s approval before they are sent. An accepted quotation becomes an invoice with one click." action={<Link href="/admin/quotations/new" className={buttonVariants({ size: "sm" })}>New quotation</Link>} />
      <form className="mb-4 flex flex-wrap items-end gap-3" action="/admin/quotations">
        <label className="type-body-sm flex flex-col gap-1">Search<input name="q" defaultValue={q.q ?? ""} placeholder="Number, title or customer" className="h-10 w-64 rounded-md border border-line bg-surface px-3" /></label>
        <label className="type-body-sm flex flex-col gap-1">Status<select name="status" defaultValue={q.status ?? ""} className="h-10 rounded-md border border-line bg-surface px-3"><option value="">All</option>{STATUSES.map((s) => <option key={s} value={s}>{s.replace("_", " ")}</option>)}</select></label>
        <button className="type-label h-10 rounded-md bg-primary px-4 text-primary-ink">Filter</button>
      </form>
      <Table caption="Quotations" head={["Quotation", "Customer", <SortHeader key="t" label="Total" field="total" base="/admin/quotations" current={q} />, <SortHeader key="s" label="Status" field="status" base="/admin/quotations" current={q} />, <SortHeader key="v" label="Valid until" field="valid_until" base="/admin/quotations" current={q} />, <SortHeader key="c" label="Created" field="created_at" base="/admin/quotations" current={q} />]} empty={r.data.length ? undefined : "No quotations yet."}>
        {r.data.map((x) => (
          <tr key={x.id}><td><Link className="type-label text-primary hover:underline" href={`/admin/quotations/${x.id}`}>{x.number}</Link><span className="type-body-sm block text-ink-muted">{x.title}</span></td>
            <td><Link className="hover:underline" href={`/admin/crm/${x.organization_id}`}>{x.organization}</Link></td><td className="whitespace-nowrap tabular-nums">{amt(x.total, x.currency)}</td><td><Status value={x.status} /></td>
            <td className="whitespace-nowrap">{formatDate(x.valid_until)}</td><td className="whitespace-nowrap">{formatDate(x.created_at)}</td></tr>
        ))}
      </Table>
      <Pager base="/admin/quotations" current={q} pagination={r.meta.pagination as Pagination | undefined} />
    </>
  );
}

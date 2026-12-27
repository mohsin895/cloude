import type { Metadata } from "next";
import Link from "next/link";
import { PageHeader } from "@/components/auth/PageHeader";
import { Pager, Status, Table } from "@/components/portal/Bits";
import { staffCatalog } from "@/lib/admin/catalog";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import type { Pagination } from "@/lib/portal/types";

export const metadata: Metadata = { title: "Quote requests" };

type Row = { id: string; number: string; status: string; contact_name: string; contact_email: string; company: string | null; currency: string; created_at: string; product: string | null; plan: string | null; organization: string | null };
const QUOTE_STATUS: Record<string, string> = { new: "pending", reviewing: "provisioning", quoted: "open", accepted: "active", declined: "cancelled", expired: "expired", withdrawn: "cancelled" };

export default async function QuoteRequestsPage({ searchParams }: { searchParams: Promise<{ status?: string; search?: string; page?: string }> }) {
  await requireStaff("quotes.manage");
  const sp = await searchParams;
  const q = new URLSearchParams(Object.entries(sp).filter(([, v]) => v) as [string, string][]);
  const res = await staffCatalog<Row[]>(`quote-requests?${q}`);
  return (
    <>
      <PageHeader title="Quote requests" description="Custom configurations and enterprise pricing requests from the website and the customer portal." />
      <form method="get" className="mb-4 flex flex-wrap gap-2">
        <input type="search" name="search" defaultValue={sp.search} placeholder="Number, email or company" aria-label="Search" className="type-body-sm h-9 flex-1 rounded-md border border-line bg-surface px-3" />
        <select name="status" defaultValue={sp.status ?? ""} aria-label="Status" className="type-body-sm h-9 rounded-md border border-line bg-surface px-3">
          <option value="">All</option><option value="open">Needs a reply</option>{["new", "reviewing", "quoted", "accepted", "declined", "expired", "withdrawn"].map((s) => <option key={s} value={s}>{s}</option>)}
        </select>
        <button className="type-label h-9 rounded-md border border-line px-3">Filter</button>
      </form>
      <Table caption="Quote requests" head={["Request", "From", "Product", "Status", "Received"]}>
        {(res.ok ? res.data : []).map((r) => (
          <tr key={r.id}>
            <td><Link href={`/admin/catalog/quotes/${r.id}`} className="type-label text-ink hover:underline">{r.number}</Link></td>
            <td>{r.contact_name}<span className="type-body-sm block text-ink-muted">{r.company ?? r.contact_email}{r.organization ? ` · customer: ${r.organization}` : ""}</span></td>
            <td>{r.product ?? "Custom"}{r.plan ? ` — ${r.plan}` : ""}</td>
            <td><span className="inline-flex items-center gap-2"><Status value={QUOTE_STATUS[r.status] ?? r.status} /><span className="type-body-sm text-ink-muted">{r.status}</span></span></td>
            <td className="type-body-sm whitespace-nowrap">{formatDateTime(r.created_at)}</td>
          </tr>
        ))}
      </Table>
      <Pager base="/admin/catalog/quotes" current={Object.fromEntries(q)} pagination={res.ok ? (res.meta.pagination as Pagination | undefined) : undefined} />
    </>
  );
}

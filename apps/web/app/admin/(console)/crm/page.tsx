import type { Metadata } from "next";
import Link from "next/link";
import { Badge } from "@nelsis/ui";
import { PageHeader } from "@/components/auth/PageHeader";
import { Pager, SortHeader, Status, Table, Unavailable } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDate } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import { num } from "@/lib/mgmt/format";
import type { Pagination } from "@/lib/mgmt/types";

export const metadata: Metadata = { title: "Customers" };
export const dynamic = "force-dynamic";

type Row = { id: string; name: string; status: string; kyc_status: string; country_code: string | null; default_currency: string; tags: string[]; parent_id: string | null; created_at: string; owner_email: string | null; enterprise: boolean; reseller: boolean; live_services: number; subscriptions: number; open_invoices: number; last_ticket_at: string | null };

export default async function Crm({ searchParams }: { searchParams: Promise<Record<string, string>> }) {
  await requireStaff("customers.view");
  const q = await searchParams;
  const query = new URLSearchParams(Object.entries({ page: q.page, status: q.status, kyc: q.kyc, segment: q.segment, tag: q.tag, q: q.q, sort: q.sort }).filter((e): e is [string, string] => Boolean(e[1])));
  const r = await backend<Row[]>(`/staff/mgmt/customers?${query}`, { auth: "staff" });
  if (!r.ok) return <Unavailable detail={r.problem.detail} />;
  const seg = (r.meta.segments ?? {}) as Record<string, number>;
  return (
    <>
      <PageHeader title="Customers" description="Every organisation with its live services, open invoices and group. Open one for the full 360° view, notes and account controls." />
      <p className="type-body-sm mb-4 flex flex-wrap gap-x-5 gap-y-1 text-ink-muted">
        <Link className="hover:text-ink" href="/admin/crm?segment=enterprise">{num(seg.enterprise)} enterprise</Link>
        <Link className="hover:text-ink" href="/admin/crm?segment=reseller">{num(seg.reseller)} resellers</Link>
        <Link className="hover:text-ink" href="/admin/crm?segment=subsidiary">{num(seg.subsidiary)} subsidiaries</Link>
        <Link className="hover:text-ink" href="/admin/crm?kyc=pending">Awaiting KYC</Link>
      </p>
      <form className="mb-4 flex flex-wrap items-end gap-3" action="/admin/crm">
        <label className="type-body-sm flex flex-col gap-1">Search<input name="q" defaultValue={q.q ?? ""} placeholder="Name, email or tax ID" className="h-10 w-64 rounded-md border border-line bg-surface px-3" /></label>
        <label className="type-body-sm flex flex-col gap-1">Status<select name="status" defaultValue={q.status ?? ""} className="h-10 rounded-md border border-line bg-surface px-3"><option value="">All</option>{["active", "suspended", "closed"].map((s) => <option key={s}>{s}</option>)}</select></label>
        <label className="type-body-sm flex flex-col gap-1">KYC<select name="kyc" defaultValue={q.kyc ?? ""} className="h-10 rounded-md border border-line bg-surface px-3"><option value="">All</option>{["none", "pending", "verified", "rejected"].map((s) => <option key={s}>{s}</option>)}</select></label>
        <label className="type-body-sm flex flex-col gap-1">Segment<select name="segment" defaultValue={q.segment ?? ""} className="h-10 rounded-md border border-line bg-surface px-3"><option value="">All</option>{["enterprise", "reseller", "subsidiary"].map((s) => <option key={s}>{s}</option>)}</select></label>
        <label className="type-body-sm flex flex-col gap-1">Tag<input name="tag" defaultValue={q.tag ?? ""} className="h-10 w-32 rounded-md border border-line bg-surface px-3" /></label>
        <button className="type-label h-10 rounded-md bg-primary px-4 text-primary-ink">Filter</button>
        {query.toString() ? <Link href="/admin/crm" className="type-body-sm text-ink-muted hover:text-ink">Clear</Link> : null}
      </form>
      <Table caption="Customers" head={[<SortHeader key="n" label="Customer" field="name" base="/admin/crm" current={q} />, "Segment", "Status", "KYC", <SortHeader key="s" label="Services" field="live_services" base="/admin/crm" current={q} />, "Subs", <SortHeader key="i" label="Open invoices" field="open_invoices" base="/admin/crm" current={q} />, <SortHeader key="c" label="Joined" field="created_at" base="/admin/crm" current={q} />]} empty={r.data.length ? undefined : "No customers match."}>
        {r.data.map((o) => (
          <tr key={o.id}>
            <td><Link href={`/admin/crm/${o.id}`} className="type-label text-primary hover:underline">{o.name}</Link><span className="type-body-sm block text-ink-muted">{o.owner_email ?? "—"}</span>
              {o.tags.length ? <span className="mt-1 flex flex-wrap gap-1">{o.tags.map((t) => <Badge key={t} tone="outline">{t}</Badge>)}</span> : null}</td>
            <td><span className="flex flex-wrap gap-1">{o.enterprise ? <Badge tone="primary">Enterprise</Badge> : null}{o.reseller ? <Badge tone="info">Reseller</Badge> : null}{o.parent_id ? <Badge tone="outline">Subsidiary</Badge> : null}{!o.enterprise && !o.reseller && !o.parent_id ? "—" : null}</span></td>
            <td><Status value={o.status} /></td><td><Status value={o.kyc_status} /></td>
            <td className="tabular-nums">{num(o.live_services)}</td><td className="tabular-nums">{num(o.subscriptions)}</td><td className="tabular-nums">{o.open_invoices > 0 ? <span className="text-warning">{num(o.open_invoices)}</span> : "0"}</td>
            <td className="whitespace-nowrap">{formatDate(o.created_at)}</td>
          </tr>
        ))}
      </Table>
      <Pager base="/admin/crm" current={q} pagination={r.meta.pagination as Pagination | undefined} />
    </>
  );
}

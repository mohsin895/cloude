import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";
import { buttonVariants } from "@nelsis/ui";
import { PageHeader } from "@/components/auth/PageHeader";
import { Pager, Table, Unavailable } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { requireStaff } from "@/lib/auth/session";
import type { Pagination } from "@/lib/mgmt/types";

export const dynamic = "force-dynamic";
export const metadata: Metadata = { title: "Report" };
type Report = { key: string; label: string; description: string; filters: { date: boolean; status: boolean; currency: boolean } };

export default async function ReportView({ params, searchParams }: { params: Promise<{ key: string }>; searchParams: Promise<Record<string, string>> }) {
  const { key } = await params;
  if (!/^[a-z-]{2,40}$/.test(key)) notFound();
  const me = await requireStaff("analytics.view");
  const q = await searchParams;
  const list = await backend<{ reports: Report[]; can_export: boolean }>("/staff/mgmt/reports", { auth: "staff" });
  if (!list.ok) return <Unavailable detail={list.problem.detail} />;
  const meta = list.data.reports.find((x) => x.key === key);
  if (!meta) return notFound();   // unknown, or not permitted for this role
  const query = new URLSearchParams(Object.entries({ page: q.page, from: q.from, to: q.to, status: q.status, currency: q.currency, q: q.q }).filter((e): e is [string, string] => Boolean(e[1])));
  const r = await backend<{ columns: { key: string; label: string; type?: string }[]; rows: Record<string, string | number | null>[] }>(`/staff/mgmt/reports/${key}?${query}`, { auth: "staff" });
  const exportQuery = new URLSearchParams({ kind: "report", key, ...Object.fromEntries(query) });
  void me;
  return (
    <>
      <PageHeader title={meta.label} description={meta.description} action={<span className="flex items-center gap-3"><Link href="/admin/reports" className="type-label text-ink-muted hover:text-ink">All reports</Link>{list.data.can_export ? <a href={`/admin/mgmt-export?${exportQuery}`} className={buttonVariants({ size: "sm", variant: "secondary" })}>Export CSV</a> : null}</span>} />
      <form className="mb-4 flex flex-wrap items-end gap-3" action={`/admin/reports/${key}`}>
        <label className="type-body-sm flex flex-col gap-1">Search<input name="q" defaultValue={q.q ?? ""} className="h-10 w-56 rounded-md border border-line bg-surface px-3" /></label>
        {meta.filters.date ? <><label className="type-body-sm flex flex-col gap-1">From<input type="date" name="from" defaultValue={q.from ?? ""} className="h-10 rounded-md border border-line bg-surface px-3" /></label><label className="type-body-sm flex flex-col gap-1">To<input type="date" name="to" defaultValue={q.to ?? ""} className="h-10 rounded-md border border-line bg-surface px-3" /></label></> : null}
        {meta.filters.status ? <label className="type-body-sm flex flex-col gap-1">Status (comma list)<input name="status" defaultValue={q.status ?? ""} className="h-10 w-44 rounded-md border border-line bg-surface px-3" /></label> : null}
        {meta.filters.currency ? <label className="type-body-sm flex flex-col gap-1">Currency<input name="currency" maxLength={3} defaultValue={q.currency ?? ""} className="h-10 w-24 rounded-md border border-line bg-surface px-3 uppercase" /></label> : null}
        <button className="type-label h-10 rounded-md bg-primary px-4 text-primary-ink">Apply</button>
        {query.toString() ? <Link href={`/admin/reports/${key}`} className="type-body-sm text-ink-muted hover:text-ink">Clear</Link> : null}
      </form>
      {!r.ok ? <Unavailable detail={r.problem.detail} /> : (
        <>
          <Table caption={meta.label} head={r.data.columns.map((c) => c.label)} empty={r.data.rows.length ? undefined : "No rows match these filters."}>
            {r.data.rows.map((row, i) => <tr key={i}>{r.data.columns.map((c) => <td key={c.key} className={typeof row[c.key] === "number" || /^-?\d+(\.\d+)?$/.test(String(row[c.key] ?? "")) ? "whitespace-nowrap tabular-nums" : undefined}>{row[c.key] === null || row[c.key] === "" ? "—" : String(row[c.key])}</td>)}</tr>)}
          </Table>
          <Pager base={`/admin/reports/${key}`} current={q} pagination={r.meta.pagination as Pagination | undefined} />
        </>
      )}
    </>
  );
}

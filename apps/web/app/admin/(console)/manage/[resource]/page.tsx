import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";
import { Badge, buttonVariants } from "@nelsis/ui";
import { PageHeader } from "@/components/auth/PageHeader";
import { Pager, SortHeader, Status, Table, Unavailable } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDate, formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import type { Pagination, ResourceSchema } from "@/lib/mgmt/types";

export const dynamic = "force-dynamic";
const SLUG = /^[a-z-]{3,30}$/;

export async function generateMetadata({ params }: { params: Promise<{ resource: string }> }): Promise<Metadata> {
  const { resource } = await params;
  return { title: resource.replace(/-/g, " ").replace(/^./, (c) => c.toUpperCase()) };
}

type Cell = string | number | null;

function cellView(type: string | undefined, v: Cell) {
  if (v === null || v === "") return "—";
  if (type === "bool") return v === "yes" || v === 1 ? <Badge tone="success" dot>Yes</Badge> : <Badge tone="neutral" dot>No</Badge>;
  if (type === "status") return <Status value={String(v)} />;
  if (type === "datetime") return <span className="whitespace-nowrap">{formatDateTime(String(v))}</span>;
  if (type === "date") return <span className="whitespace-nowrap">{formatDate(String(v))}</span>;
  return String(v);
}

export default async function ResourceList({ params, searchParams }: { params: Promise<{ resource: string }>; searchParams: Promise<Record<string, string>> }) {
  const { resource } = await params;
  if (!SLUG.test(resource)) notFound();
  await requireStaff();
  const q = await searchParams;
  const query = new URLSearchParams(Object.entries(q).filter(([k, v]) => v && /^[a-z_]+$/.test(k) && k !== "format"));
  const res = await backend<{ rows: Record<string, Cell & string>[]; schema: ResourceSchema }>(`/staff/mgmt/resources/${resource}?${query}`, { auth: "staff" });
  if (!res.ok) {
    if (res.problem.status === 404) notFound();
    return <Unavailable detail={res.problem.detail} />;
  }
  const { rows, schema } = res.data;
  const base = `/admin/manage/${resource}`;
  const filterable = Object.entries(schema.filters);
  const exportQuery = new URLSearchParams({ kind: "resource", key: resource, ...Object.fromEntries(query) });
  return (
    <>
      <PageHeader title={schema.label} action={<span className="flex gap-2">
        {schema.can_export ? <a href={`/admin/mgmt-export?${exportQuery}`} className={buttonVariants({ size: "sm", variant: "secondary" })}>Export CSV</a> : null}
        {schema.can_create ? <Link href={`${base}/new`} className={buttonVariants({ size: "sm" })}>New</Link> : null}
      </span>} />
      <form className="mb-4 flex flex-wrap items-end gap-3" action={base}>
        <label className="type-body-sm flex flex-col gap-1">Search<input name="q" defaultValue={q.q ?? ""} className="h-10 w-64 rounded-md border border-line bg-surface px-3" /></label>
        {filterable.map(([name, options]) => (
          <label key={name} className="type-body-sm flex flex-col gap-1">{name.replace(/_/g, " ")}
            {options ? <select name={name} defaultValue={q[name] ?? ""} className="h-10 rounded-md border border-line bg-surface px-3"><option value="">All</option>{options.map((o) => <option key={o} value={o}>{o}</option>)}</select>
              : <input name={name} defaultValue={q[name] ?? ""} className="h-10 w-40 rounded-md border border-line bg-surface px-3" />}
          </label>
        ))}
        <button className="type-label h-10 rounded-md bg-primary px-4 text-primary-ink">Filter</button>
        {query.toString() ? <Link href={base} className="type-body-sm text-ink-muted hover:text-ink">Clear</Link> : null}
      </form>
      <Table caption={schema.label} head={[...schema.columns.map((c) => schema.sort.includes(c.key) ? <SortHeader key={c.key} label={c.label} field={c.key} base={base} current={q} /> : c.label), <span key="a" className="sr-only">Actions</span>]} empty={rows.length ? undefined : "Nothing here yet."}>
        {rows.map((r) => (
          <tr key={r.id}>
            {schema.columns.map((c, i) => <td key={c.key}>{i === 0 ? <Link className="type-label text-primary hover:underline" href={`${base}/${r.id}`}>{cellView(c.type, r[c.key] ?? null)}</Link> : cellView(c.type, r[c.key] ?? null)}</td>)}
            <td className="text-right"><Link className="type-body-sm text-ink-muted hover:text-ink" href={`${base}/${r.id}`}>{schema.can_edit ? "Edit" : "View"}</Link></td>
          </tr>
        ))}
      </Table>
      <Pager base={base} current={q} pagination={res.meta.pagination as Pagination | undefined} />
    </>
  );
}

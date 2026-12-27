import type { Metadata } from "next";
import Link from "next/link";
import { PageHeader } from "@/components/auth/PageHeader";
import { DomainsNav } from "@/components/admin/DomainsNav";
import { Pager, Status, Table } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDate, formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import type { StaffDomain } from "@/lib/domains/staff";
import type { Pagination } from "@/lib/portal/types";

export const metadata: Metadata = { title: "All domains" };
export const dynamic = "force-dynamic";

export default async function Portfolio({ searchParams }: { searchParams: Promise<Record<string, string>> }) {
  await requireStaff("services.view");
  const q = await searchParams;
  const query = new URLSearchParams(Object.entries({ page: q.page, search: q.search, status: q.status, problem: q.problem }).filter((e): e is [string, string] => Boolean(e[1])));
  const res = await backend<StaffDomain[]>(`/staff/domains/domains?${query}`, { auth: "staff" });
  return (
    <>
      <PageHeader title="All domains" description="Every customer domain, with what the registrar last told us." />
      <DomainsNav active="/admin/domains/portfolio" />
      <form className="mb-4 flex flex-wrap items-end gap-3" role="search">
        <label className="type-body-sm flex flex-col gap-1">Search<input name="search" defaultValue={q.search ?? ""} className="type-body-md h-10 rounded-md border border-line bg-surface px-3" /></label>
        <label className="type-body-sm flex items-center gap-2"><input type="checkbox" name="problem" value="1" defaultChecked={q.problem === "1"} className="size-4" />Only domains with a problem</label>
        <button className="type-label h-10 rounded-md border border-line px-4">Filter</button>
      </form>
      {!res.ok ? <p className="text-danger">{res.problem.detail}</p> : (
        <>
          <Table caption="Domains" head={["Domain", "Customer", "Status", "Expires", "Registrar", "Last synced"]} empty={res.data.length ? undefined : "No domains match."}>
            {res.data.map((d) => (
              <tr key={d.id} data-testid="staff-domain">
                <td><Link href={`/admin/domains/portfolio/${d.id}`} className="type-label text-primary underline">{d.fqdn}</Link></td>
                <td>{d.organization_name ?? "—"}</td>
                <td><Status value={d.status} />{d.transfer_state ? <span className="type-body-sm block text-ink-muted">transfer: {d.transfer_state}</span> : null}{d.sync_error ? <span className="type-body-sm block text-danger">{d.sync_error}</span> : null}</td>
                <td className="whitespace-nowrap">{formatDate(d.expires_at)}</td>
                <td>{d.registrar ?? <span className="text-ink-subtle">none</span>}</td>
                <td className="whitespace-nowrap">{d.registrar_synced_at ? formatDateTime(d.registrar_synced_at) : "Never"}</td>
              </tr>
            ))}
          </Table>
          <Pager base="/admin/domains/portfolio" current={q} pagination={res.meta.pagination as Pagination | undefined} />
        </>
      )}
    </>
  );
}

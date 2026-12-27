import type { Metadata } from "next";
import Link from "next/link";
import { Badge } from "@nelsis/ui";
import { PageHeader } from "@/components/auth/PageHeader";
import { DomainsNav } from "@/components/admin/DomainsNav";
import { Pager, Status, Table } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import { ACTION_LABEL, type DomainOp } from "@/lib/domains/staff";
import type { Pagination } from "@/lib/portal/types";

export const metadata: Metadata = { title: "Domain operations" };
export const dynamic = "force-dynamic";

export default async function Operations({ searchParams }: { searchParams: Promise<Record<string, string>> }) {
  await requireStaff("services.view");
  const q = await searchParams;
  const query = new URLSearchParams(Object.entries({ page: q.page, status: q.status, search: q.search }).filter((e): e is [string, string] => Boolean(e[1])));
  const res = await backend<DomainOp[]>(`/staff/domains/operations?${query}`, { auth: "staff" });
  return (
    <>
      <PageHeader title="Domain operations" description="Everything we asked a registrar to do. A change whose result could not be confirmed is never sent again: it is checked by reading the registrar, then left for staff in “needs review”." />
      <DomainsNav active="/admin/domains/operations" />
      <p className="type-body-sm mb-4 flex flex-wrap gap-3">
        {[["", "All"], ["needs_review", "Needs review"], ["failed", "Failed"], ["waiting", "Waiting on registrar"], ["queued", "Queued"], ["succeeded", "Done"]].map(([v, l]) => (
          <Link key={v} href={v ? `/admin/domains/operations?status=${v}` : "/admin/domains/operations"} className={(q.status ?? "") === v ? "font-semibold text-ink" : "text-primary underline"}>{l}</Link>
        ))}
      </p>
      {!res.ok ? <p className="text-danger">{res.problem.detail}</p> : (
        <>
          <Table caption="Operations" head={["When", "Change", "Domain", "Status"]} empty={res.data.length ? undefined : "Nothing here."}>
            {res.data.map((o) => (
              <tr key={o.id} data-testid="domain-operation"><td className="whitespace-nowrap">{formatDateTime(o.created_at)}</td>
                <td><Link href={`/admin/domains/operations/${o.id}`} className="text-primary underline">{ACTION_LABEL[o.action] ?? o.action}</Link><span className="type-body-sm block text-ink-muted">attempt {o.attempts} · {o.phase ?? "—"}</span></td>
                <td>{o.domain_id ? <Link href={`/admin/domains/portfolio/${o.domain_id}`} className="underline">{o.fqdn}</Link> : o.fqdn}</td>
                <td><Status value={o.status} />{o.error_kind ? <Badge tone={o.error_kind === "transient" ? "warning" : "danger"} className="ml-2">{o.error_kind}</Badge> : null}{o.error ? <span className="type-body-sm block text-danger">{o.error}</span> : null}</td></tr>
            ))}
          </Table>
          <Pager base="/admin/domains/operations" current={q} pagination={res.meta.pagination as Pagination | undefined} />
        </>
      )}
    </>
  );
}

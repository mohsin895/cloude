import type { Metadata } from "next";
import Link from "next/link";
import { Badge } from "@nelsis/ui";
import { PageHeader } from "@/components/auth/PageHeader";
import { ActionButton } from "@/components/admin/EntityForm";
import { ComputeNav } from "@/components/admin/ComputeNav";
import { Pager, Status, Table } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import type { StaffOperation } from "@/lib/compute/staff";
import type { Pagination } from "@/lib/portal/types";

export const metadata: Metadata = { title: "Server operations" };
export const dynamic = "force-dynamic";

export default async function Operations({ searchParams }: { searchParams: Promise<Record<string, string>> }) {
  const me = await requireStaff("services.view");
  const q = await searchParams;
  const query = new URLSearchParams(Object.entries({ page: q.page, status: q.status }).filter((e): e is [string, string] => Boolean(e[1])));
  const res = await backend<StaffOperation[]>(`/staff/compute/operations?${query}`, { auth: "staff" });
  const counts = (res.ok ? res.meta.counts : {}) as Record<string, number>;
  const act = me.permissions.includes("compute.manage");
  return (
    <>
      <PageHeader title="Server operations" description="The audit trail and retry queue. Transient failures retry with backoff; provider refusals and credential problems stop and wait for staff. A change whose result cannot be confirmed is marked ambiguous and is never repeated automatically." />
      <ComputeNav active="/admin/compute/operations" />
      <p className="type-body-sm mb-4 flex flex-wrap gap-3">
        {[["", "All"], ["retrying", "Retrying"], ["failed,dead", "Failed"], ["queued,running,waiting", "In progress"], ["succeeded", "Done"]].map(([v, l]) => (
          <Link key={v} href={v ? `/admin/compute/operations?status=${v}` : "/admin/compute/operations"} className={(q.status ?? "") === v ? "font-semibold text-ink" : "text-primary underline"}>{l}{v ? ` (${v.split(",").reduce((n, s) => n + (counts[s] ?? 0), 0)})` : ""}</Link>
        ))}
      </p>
      {!res.ok ? <p className="text-danger">{res.problem.detail}</p> : (
        <>
          <Table caption="Operations" head={["When", "Change", "Server", "Status", ""]} empty={res.data.length ? undefined : "Nothing here."}>
            {res.data.map((o) => (
              <tr key={o.id} data-testid="compute-operation"><td className="whitespace-nowrap">{formatDateTime(o.created_at)}</td><td><Link href={`/admin/compute/operations/${o.id}`} className="text-primary underline">{o.label}</Link><span className="type-body-sm block text-ink-muted">attempt {o.attempts}/{o.max_attempts ?? "—"} · {o.stage ?? "—"}</span></td>
                <td>{o.server_id ? <Link href={`/admin/compute/servers/${o.server_id}`} className="underline">{o.hostname ?? o.server_id}</Link> : "—"}</td>
                <td><Status value={o.status} />{o.error_kind ? <Badge tone={o.error_kind === "transient" ? "warning" : "danger"} className="ml-2">{o.error_kind}</Badge> : null}{o.error ? <span className="type-body-sm block text-danger">{o.error}</span> : null}</td>
                <td>{act && ["failed", "dead"].includes(o.status) && o.error_kind !== "ambiguous" ? <ActionButton area="compute" path={`operations/${o.id}/retry`} label="Retry" variant="secondary" /> : null}
                  {act && ["queued", "retrying"].includes(o.status) ? <ActionButton area="compute" path={`operations/${o.id}/cancel`} label="Cancel" confirm="Cancel this change before it is sent?" /> : null}</td></tr>
            ))}
          </Table>
          <Pager base="/admin/compute/operations" current={q} pagination={res.meta.pagination as Pagination | undefined} />
        </>
      )}
    </>
  );
}

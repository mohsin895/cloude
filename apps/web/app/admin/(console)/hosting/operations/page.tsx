import type { Metadata } from "next";
import Link from "next/link";
import { Badge } from "@nelsis/ui";
import { PageHeader } from "@/components/auth/PageHeader";
import { ActionButton } from "@/components/admin/EntityForm";
import { HostingNav } from "@/components/admin/HostingNav";
import { Pager, Status, Table } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import type { HostingOperation } from "@/lib/hosting/types";
import type { Pagination } from "@/lib/portal/types";

export const metadata: Metadata = { title: "Hosting operations" };
export const dynamic = "force-dynamic";

export default async function Operations({ searchParams }: { searchParams: Promise<Record<string, string>> }) {
  const me = await requireStaff("services.view");
  const q = await searchParams;
  const query = new URLSearchParams(Object.entries({ page: q.page, status: q.status }).filter((e): e is [string, string] => Boolean(e[1])));
  const res = await backend<HostingOperation[]>(`/staff/hosting/operations?${query}`, { auth: "staff" });
  const counts = (res.ok ? res.meta.counts : {}) as Record<string, number>;
  const act = me.permissions.includes("services.manage");
  return (
    <>
      <PageHeader title="Operations" description="The retry queue. Transient failures (network, timeouts, 5xx) retry with backoff; refusals and credential problems stop and wait for staff." />
      <HostingNav active="/admin/hosting/operations" />
      <p className="type-body-sm mb-4 flex flex-wrap gap-2">
        {[["", "All"], ["retrying", "Retrying"], ["failed,dead", "Failed"], ["queued,running", "Waiting"], ["succeeded", "Done"]].map(([v, l]) => (
          <Link key={v} href={v ? `/admin/hosting/operations?status=${v}` : "/admin/hosting/operations"} className={(q.status ?? "") === v ? "font-semibold text-ink" : "text-primary underline"}>
            {l}{v ? ` (${v.split(",").reduce((n, s) => n + (counts[s] ?? 0), 0)})` : ""}
          </Link>
        ))}
      </p>
      {!res.ok ? <p className="text-danger">{res.problem.detail}</p> : (
        <>
          <Table caption="Operations" head={["When", "Change", "Account", "Server", "Status", ""]} empty={res.data.length ? undefined : "Nothing here."}>
            {res.data.map((o) => (
              <tr key={o.id}><td className="whitespace-nowrap">{formatDateTime(o.created_at)}</td><td><Link href={`/admin/hosting/operations/${o.id}`} className="text-primary underline">{o.label}</Link>{o.summary ? <span className="type-body-sm block text-ink-muted">{o.summary}</span> : null}</td>
                <td>{o.hosting_account_id ? <Link href={`/admin/hosting/accounts/${o.hosting_account_id}`} className="underline">{o.account}</Link> : o.account}</td><td>{o.server}</td>
                <td><Status value={o.status} />{o.error_kind ? <Badge tone={o.error_kind === "transient" ? "warning" : "danger"} className="ml-2">{o.error_kind}</Badge> : null}{o.error ? <span className="type-body-sm block text-danger">{o.error}</span> : null}</td>
                <td>{act && ["failed", "dead"].includes(o.status) ? <ActionButton area="hosting" path={`operations/${o.id}/retry`} label="Retry" variant="secondary" /> : null}
                  {act && ["queued", "retrying"].includes(o.status) ? <ActionButton area="hosting" path={`operations/${o.id}/cancel`} label="Cancel" confirm="Cancel this operation? A cancelled create marks the account as failed." /> : null}</td></tr>
            ))}
          </Table>
          <Pager base="/admin/hosting/operations" current={q} pagination={res.meta.pagination as Pagination | undefined} />
        </>
      )}
    </>
  );
}

import type { Metadata } from "next";
import Link from "next/link";
import { Badge } from "@nelsis/ui";
import { PageHeader } from "@/components/auth/PageHeader";
import { EmailNav } from "@/components/admin/EmailNav";
import { Pager, Status, Table } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import type { Pagination } from "@/lib/portal/types";
import { MAIL_ACTION, type StaffMailOp } from "@/lib/email/staff";

export const metadata: Metadata = { title: "Email operations" };
export const dynamic = "force-dynamic";

export default async function MailOperations({ searchParams }: { searchParams: Promise<Record<string, string>> }) {
  await requireStaff("services.view");
  const q = await searchParams;
  const query = new URLSearchParams(Object.entries({ page: q.page, status: q.status, search: q.search }).filter((e): e is [string, string] => Boolean(e[1])));
  const res = await backend<StaffMailOp[]>(`/staff/email/operations?${query}`, { auth: "staff" });
  return (
    <>
      <PageHeader title="Email operations" description="Everything we asked a mail platform to do. A change whose result could not be confirmed is never sent again: it is checked by reading the platform, then left for staff in “needs review”." />
      <EmailNav active="/admin/email/operations" />
      <p className="type-body-sm mb-4 flex flex-wrap gap-3">
        {[["", "All"], ["needs_review", "Needs review"], ["failed", "Failed"], ["waiting", "Waiting"], ["queued", "Queued"], ["succeeded", "Done"]].map(([v, l]) => (
          <Link key={v} href={v ? `/admin/email/operations?status=${v}` : "/admin/email/operations"} className={(q.status ?? "") === v ? "font-semibold text-ink" : "text-primary underline"}>{l}</Link>
        ))}
      </p>
      {!res.ok ? <p className="text-danger">{res.problem.detail}</p> : (
        <>
          <Table caption="Operations" head={["When", "Change", "Subject", "Status"]} empty={res.data.length ? undefined : "Nothing here."}>
            {res.data.map((o) => (
              <tr key={o.id} data-testid="mail-operation"><td className="whitespace-nowrap">{formatDateTime(o.created_at)}</td>
                <td><Link href={`/admin/email/operations/${o.id}`} className="text-primary underline">{MAIL_ACTION[o.action] ?? o.action}</Link><span className="type-body-sm block text-ink-muted">attempt {o.attempts} · {o.phase ?? "—"}</span></td>
                <td className="type-mono-sm break-all">{o.subject ?? "—"}</td>
                <td><Status value={o.status} />{o.error_kind ? <Badge tone={o.error_kind === "transient" ? "warning" : "danger"} className="ml-2">{o.error_kind}</Badge> : null}{o.error ? <span className="type-body-sm block text-danger">{o.error}</span> : null}</td></tr>
            ))}
          </Table>
          <Pager base="/admin/email/operations" current={q} pagination={res.meta.pagination as Pagination | undefined} />
        </>
      )}
    </>
  );
}

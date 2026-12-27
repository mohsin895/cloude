import type { Metadata } from "next";
import Link from "next/link";
import { PageHeader } from "@/components/auth/PageHeader";
import { EmailNav } from "@/components/admin/EmailNav";
import { Pager, Status, Table } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import { megabytes } from "@/lib/portal/format";
import type { Pagination } from "@/lib/portal/types";
import type { StaffMailbox } from "@/lib/email/staff";

export const metadata: Metadata = { title: "Mailboxes" };
export const dynamic = "force-dynamic";

export default async function Mailboxes({ searchParams }: { searchParams: Promise<Record<string, string>> }) {
  await requireStaff("services.view");
  const q = await searchParams;
  const query = new URLSearchParams(Object.entries({ page: q.page, status: q.status, search: q.search }).filter((e): e is [string, string] => Boolean(e[1])));
  const res = await backend<StaffMailbox[]>(`/staff/email/mailboxes?${query}`, { auth: "staff" });
  return (
    <>
      <PageHeader title="Mailboxes" description="Every customer mailbox. Passwords are never shown here." />
      <EmailNav active="/admin/email/mailboxes" />
      <form method="get" className="mb-4 flex gap-2"><input type="search" name="search" defaultValue={q.search} placeholder="Search addresses" aria-label="Search addresses" className="type-body-sm h-9 flex-1 rounded-md border border-line bg-surface px-3" /><button className="type-label h-9 rounded-md border border-line px-3">Search</button></form>
      {!res.ok ? <p className="text-danger">{res.problem.detail}</p> : (
        <>
          <Table caption="Mailboxes" head={["Address", "Storage", "Status", "Usage checked"]} empty={res.data.length ? undefined : "No mailboxes."}>
            {res.data.map((b) => (
              <tr key={b.id} data-testid="staff-mailbox"><td className="type-mono-sm">{b.domain_id ? <Link href={`/admin/email/domains/${b.domain_id}`} className="text-primary underline">{b.address}</Link> : b.address}</td>
                <td>{b.used_mb !== null ? `${megabytes(b.used_mb)} of ${megabytes(b.quota_mb)}` : megabytes(b.quota_mb)}</td><td><Status value={b.status} />{b.error ? <span className="type-body-sm block text-danger">{b.error}</span> : null}</td>
                <td>{b.usage_synced_at ? formatDateTime(b.usage_synced_at) : "Never"}</td></tr>
            ))}
          </Table>
          <Pager base="/admin/email/mailboxes" current={q} pagination={res.meta.pagination as Pagination | undefined} />
        </>
      )}
    </>
  );
}

import type { Metadata } from "next";
import Link from "next/link";
import { PageHeader } from "@/components/auth/PageHeader";
import { EmailNav } from "@/components/admin/EmailNav";
import { Pager, Status, Table } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { requireStaff } from "@/lib/auth/session";
import type { Pagination } from "@/lib/portal/types";
import type { StaffMailDomain } from "@/lib/email/staff";

export const metadata: Metadata = { title: "Email domains" };
export const dynamic = "force-dynamic";

export default async function MailDomains({ searchParams }: { searchParams: Promise<Record<string, string>> }) {
  await requireStaff("services.view");
  const q = await searchParams;
  const query = new URLSearchParams(Object.entries({ page: q.page, status: q.status, search: q.search }).filter((e): e is [string, string] => Boolean(e[1])));
  const res = await backend<StaffMailDomain[]>(`/staff/email/domains?${query}`, { auth: "staff" });
  return (
    <>
      <PageHeader title="Email domains" description="Every customer domain on business email, with what DNS and the mail platform currently report." />
      <EmailNav active="/admin/email/domains" />
      <form method="get" className="mb-4 flex gap-2"><input type="search" name="search" defaultValue={q.search} placeholder="Search domains" aria-label="Search domains" className="type-body-sm h-9 flex-1 rounded-md border border-line bg-surface px-3" /><button className="type-label h-9 rounded-md border border-line px-3">Search</button></form>
      {!res.ok ? <p className="text-danger">{res.problem.detail}</p> : (
        <>
          <Table caption="Email domains" head={["Domain", "Customer", "Platform", "DNS", "Mailboxes"]} empty={res.data.length ? undefined : "No email domains."}>
            {res.data.map((d) => (
              <tr key={d.id} data-testid="staff-mail-domain">
                <td><Link href={`/admin/email/domains/${d.id}`} className="text-primary underline">{d.domain}</Link><span className="type-body-sm block"><Status value={d.ownership === "verified" ? d.status : "needs_verification"} /></span></td>
                <td>{d.organization_name ?? "—"}</td>
                <td>{d.account ?? "—"}<span className="type-body-sm block text-ink-muted">{d.provider_state}</span></td>
                <td className="type-body-sm"><span className="inline-flex flex-wrap items-center gap-x-2">MX <Status value={d.dns_status.mx} /> SPF <Status value={d.dns_status.spf} /> DKIM <Status value={d.dns_status.dkim} /> DMARC <Status value={d.dns_status.dmarc} /></span></td>
                <td className="tabular-nums">{d.mailboxes}</td>
              </tr>
            ))}
          </Table>
          <Pager base="/admin/email/domains" current={q} pagination={res.meta.pagination as Pagination | undefined} />
        </>
      )}
    </>
  );
}

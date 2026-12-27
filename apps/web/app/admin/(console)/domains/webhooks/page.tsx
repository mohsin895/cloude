import type { Metadata } from "next";
import { PageHeader } from "@/components/auth/PageHeader";
import { DomainsNav } from "@/components/admin/DomainsNav";
import { Pager, Table } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import type { WebhookEvent } from "@/lib/domains/staff";
import type { Pagination } from "@/lib/portal/types";

export const metadata: Metadata = { title: "Registrar webhooks" };
export const dynamic = "force-dynamic";

export default async function Webhooks({ searchParams }: { searchParams: Promise<Record<string, string>> }) {
  await requireStaff("services.view");
  const q = await searchParams;
  const res = await backend<WebhookEvent[]>(`/staff/domains/webhook-events${q.page ? `?page=${encodeURIComponent(q.page)}` : ""}`, { auth: "staff" });
  return (
    <>
      <PageHeader title="Registrar webhooks" description="Events registrars have sent. They are treated only as a hint to re-read the domain from the registrar; a webhook alone never marks a domain registered, renewed or transferred." />
      <DomainsNav active="/admin/domains/webhooks" />
      {!res.ok ? <p className="text-danger">{res.problem.detail}</p> : (
        <>
          <Table caption="Webhook events" head={["Received", "Event", "Domain", "Outcome"]} empty={res.data.length ? undefined : "No webhook events yet."}>
            {res.data.map((e) => <tr key={e.id}><td className="whitespace-nowrap">{formatDateTime(e.created_at)}</td><td>{e.event ?? "—"}</td><td>{e.fqdn ?? "—"}</td><td>{e.status}{e.note ? <span className="type-body-sm block text-ink-muted">{e.note}</span> : null}</td></tr>)}
          </Table>
          <Pager base="/admin/domains/webhooks" current={q} pagination={res.meta.pagination as Pagination | undefined} />
        </>
      )}
    </>
  );
}

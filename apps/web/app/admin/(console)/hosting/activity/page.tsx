import type { Metadata } from "next";
import Link from "next/link";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { HostingNav } from "@/components/admin/HostingNav";
import { Status, Table } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";

export const metadata: Metadata = { title: "Webhooks & migrations" };
export const dynamic = "force-dynamic";

export default async function Activity() {
  await requireStaff("services.view");
  const [events, migrations] = await Promise.all([
    backend<{ id: string; server: string; type: string; username: string | null; status: string; result: string | null; received_at: string }[]>("/staff/hosting/webhook-events", { auth: "staff" }),
    backend<{ id: string; hosting_account_id: string; domain: string; from: string; to: string; status: string; created_at: string }[]>("/staff/hosting/migrations", { auth: "staff" }),
  ]);
  return (
    <>
      <PageHeader title="Webhooks & migrations" />
      <HostingNav active="/admin/hosting/activity" />
      <Section title="Webhook events" description="Signed notifications from panel hook scripts. Each one queues a check of the account at the panel.">
        {events.ok ? (
          <Table caption="Webhook events" head={["Received", "Server", "Event", "Account", "Result"]} empty={events.data.length ? undefined : "No events yet."}>
            {events.data.map((e) => <tr key={e.id}><td className="whitespace-nowrap">{formatDateTime(e.received_at)}</td><td>{e.server}</td><td className="type-mono-sm">{e.type}</td><td className="type-mono-sm">{e.username ?? "—"}</td><td><Status value={e.status} /><span className="type-body-sm block text-ink-muted">{e.result}</span></td></tr>)}
          </Table>
        ) : <p className="text-danger">{events.problem.detail}</p>}
      </Section>
      <Section title="Server moves">
        {migrations.ok ? (
          <Table caption="Migrations" head={["Started", "Account", "From → to", "Status"]} empty={migrations.data.length ? undefined : "No moves yet."}>
            {migrations.data.map((m) => <tr key={m.id}><td className="whitespace-nowrap">{formatDateTime(m.created_at)}</td><td><Link href={`/admin/hosting/accounts/${m.hosting_account_id}`} className="text-primary underline">{m.domain}</Link></td><td>{m.from} → {m.to}</td><td><Status value={m.status} /></td></tr>)}
          </Table>
        ) : <p className="text-danger">{migrations.problem.detail}</p>}
      </Section>
    </>
  );
}

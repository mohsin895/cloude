import type { Metadata } from "next";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { Pager, Status, Table, Unavailable } from "@/components/portal/Bits";
import { ActionButton } from "@/components/admin/EntityForm";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import type { Pagination, PlatformEndpoint, QueueRow } from "@/lib/integrations/types";
import { EndpointForm } from "../IntegrationForms";
import { IntegrationsNav } from "../IntegrationsNav";

export const metadata: Metadata = { title: "Webhooks and retry queue" };
export const dynamic = "force-dynamic";

type Inbound = { generic: string; native: { path: string; name: string | null }[] };

export default async function Webhooks({ searchParams }: { searchParams: Promise<Record<string, string>> }) {
  const me = await requireStaff("integrations.view");
  const q = await searchParams;
  const status = ["pending", "retrying", "failed", "abandoned", "delivered"].includes(q.status ?? "") ? q.status : "pending,retrying,failed";
  const [ev, ep, queue, inbound] = await Promise.all([
    backend<{ type: string; description: string }[]>("/staff/integrations/webhooks/events", { auth: "staff" }),
    backend<PlatformEndpoint[]>("/staff/integrations/webhooks/endpoints", { auth: "staff" }),
    backend<QueueRow[]>(`/staff/integrations/webhooks/queue?${new URLSearchParams({ status: status as string, ...(q.page ? { page: q.page } : {}) })}`, { auth: "staff" }),
    backend<Inbound>("/staff/integrations/webhooks/inbound", { auth: "staff" }),
  ]);
  if (!ev.ok) return <Unavailable detail={ev.problem.detail} />;
  const manage = me.permissions.includes("integrations.manage");
  const counts = ((queue.ok ? queue.meta : {}) as { counts?: Record<string, number> }).counts ?? {};
  return (
    <>
      <PageHeader title="Webhooks and retry queue" description="Outgoing events are signed, sent over HTTPS to public addresses only, and retried with growing delays. An endpoint that keeps failing is switched off and an alert is raised. Delivery can lag by up to about two minutes." />
      <IntegrationsNav current="/webhooks" />
      <Section title="Events" description="Every event that can be subscribed to, by platform endpoints and by customers.">
        <Table caption="Events" head={["Event", "When it is sent"]}>{ev.data.map((e) => <tr key={e.type}><td className="type-mono-sm">{e.type}</td><td>{e.description}</td></tr>)}</Table>
      </Section>
      <Section title="Platform endpoints" description="Receive the chosen events from every organisation. Use for your own back office; customers manage their own endpoints in their developer portal.">
        {ep.ok ? (
          <Table caption="Platform endpoints" head={["Endpoint", "Events", "State", "Last success", ""]} empty="No platform endpoints.">
            {ep.data.map((e) => (
              <tr key={e.id}>
                <td className="break-all"><span className="type-mono-sm">{e.url}</span>{e.description ? <span className="type-body-sm block text-ink-muted">{e.description}</span> : null}</td>
                <td className="type-body-sm">{e.events.join(", ")}</td>
                <td><Status value={e.enabled ? "active" : "disabled"} />{e.disabled_reason ? <span className="type-body-sm block max-w-xs text-danger">{e.disabled_reason}</span> : null}</td>
                <td className="whitespace-nowrap">{e.last_success_at ? formatDateTime(e.last_success_at) : "—"}</td>
                <td className="whitespace-nowrap">{manage ? <span className="flex gap-2">
                  <ActionButton area="integrations" label="Send test" path={`webhooks/endpoints/${e.id}/test`} method="POST" variant="secondary" />
                  <ActionButton area="integrations" label={e.enabled ? "Disable" : "Enable"} path={`webhooks/endpoints/${e.id}`} method="PATCH" body={{ enabled: !e.enabled }} variant="secondary" />
                  <ActionButton area="integrations" label="Delete" path={`webhooks/endpoints/${e.id}`} method="DELETE" confirm="Delete this endpoint and its delivery history?" className="text-danger" />
                </span> : null}</td>
              </tr>
            ))}
          </Table>
        ) : <Unavailable detail={ep.problem.detail} />}
        {manage ? <div className="mt-6"><h3 className="type-heading-sm mb-3 text-ink">Add a platform endpoint</h3><EndpointForm events={ev.data} /></div> : null}
      </Section>
      <Section title="Retry queue" description={`Deliveries from all endpoints, platform and customer. Pending ${counts.pending ?? 0} · retrying ${counts.retrying ?? 0} · failed ${counts.failed ?? 0} · abandoned ${counts.abandoned ?? 0}.`}>
        <nav aria-label="Queue filter" className="mb-4 flex flex-wrap gap-2">{[["", "Needs attention"], ["delivered", "Delivered"], ["abandoned", "Abandoned"]].map(([v, l]) => <a key={v} href={`/admin/integrations/webhooks${v ? `?status=${v}` : ""}`} aria-current={(q.status ?? "") === v ? "page" : undefined} className={`type-label rounded-md border px-3 py-1 ${(q.status ?? "") === v ? "border-primary bg-primary-soft text-ink" : "border-line text-ink-muted hover:text-ink"}`}>{l}</a>)}</nav>
        {queue.ok ? (
          <>
            <Table caption="Retry queue" head={["Event", "Organisation", "Receiver", "Status", "Attempts", "Last result", ""]} empty={queue.data.length ? undefined : "Nothing here."}>
              {queue.data.map((d) => (
                <tr key={d.id}>
                  <td className="type-mono-sm">{d.event_type}</td><td>{d.organization}</td><td className="type-body-sm">{d.host ?? "—"}</td>
                  <td><Status value={d.status} />{d.next_attempt_at && d.status === "retrying" ? <span className="type-body-sm block text-ink-muted">next {formatDateTime(d.next_attempt_at)}</span> : null}</td>
                  <td className="tabular-nums">{d.attempts}</td>
                  <td className="type-body-sm">{d.last_status_code ? `HTTP ${d.last_status_code}` : "—"}{d.last_error ? <span className="block max-w-xs text-danger">{d.last_error}</span> : null}</td>
                  <td className="whitespace-nowrap">{manage && d.status !== "delivered" ? <span className="flex gap-2"><ActionButton area="integrations" label="Retry now" path={`webhooks/deliveries/${d.id}/retry`} method="POST" variant="secondary" />{d.status !== "abandoned" ? <ActionButton area="integrations" label="Abandon" path={`webhooks/deliveries/${d.id}/abandon`} method="POST" confirm="Stop retrying this delivery?" /> : null}</span> : null}</td>
                </tr>
              ))}
            </Table>
            <Pager base="/admin/integrations/webhooks" current={q} pagination={(queue.meta as { pagination?: Pagination } | undefined)?.pagination} />
          </>
        ) : <Unavailable detail={queue.problem.detail} />}
      </Section>
      <Section title="Inbound receivers" description="Addresses other services call. The generic receiver is per connection (see the connection page) and only verifies a signature and logs. The others are provided by the modules that own them and use their own verification.">
        {inbound.ok ? (
          <Table caption="Inbound receivers" head={["Path", "Route"]}>
            <tr><td className="type-mono-sm">{inbound.data.generic}</td><td>Generic, per connection</td></tr>
            {inbound.data.native.map((n) => <tr key={n.path}><td className="type-mono-sm break-all">{n.path}</td><td className="type-body-sm">{n.name ?? ""}</td></tr>)}
          </Table>
        ) : <Unavailable detail={inbound.problem.detail} />}
      </Section>
    </>
  );
}

import type { Metadata } from "next";
import { notFound } from "next/navigation";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { Notice } from "@/components/auth/Notice";
import { Back, Pager, Status, Table, Unavailable } from "@/components/portal/Bits";
import { formatDateTime } from "@/lib/auth/format";
import type { Catalog, Pagination, WebhookDelivery, WebhookEndpoint } from "@/lib/developer/types";
import { getActiveOrg, portal } from "@/lib/portal/org";
import { DeveloperNav } from "../../DeveloperNav";
import { EndpointActions, RetryButton, WebhookForm } from "../../DeveloperForms";

export const metadata: Metadata = { title: "Webhook endpoint" };
export const dynamic = "force-dynamic";

export default async function EndpointPage({ params, searchParams }: { params: Promise<{ id: string }>; searchParams: Promise<Record<string, string>> }) {
  const { id } = await params;
  const q = await searchParams;
  const a = await getActiveOrg();
  if (!a) return null;
  if (!a.can("api_tokens.manage")) return <Notice tone="info">Owners and administrators manage webhook endpoints.</Notice>;
  const [list, del, cat] = await Promise.all([
    portal<WebhookEndpoint[]>(a.org.id, "developer/webhooks"),
    portal<WebhookDelivery[]>(a.org.id, `developer/webhooks/${id}/deliveries`, { query: { page: q.page } }),
    portal<Catalog>(a.org.id, "developer/catalog"),
  ]);
  if (!list.ok) return <Unavailable detail={list.problem.detail} />;
  const e = list.data.find((x) => x.id === id);
  if (!e) notFound();
  return (
    <>
      <Back href="/account/developer/webhooks" label="All endpoints" />
      <PageHeader title="Webhook endpoint" description={<span className="break-all">{e.url}</span>} />
      <DeveloperNav current="/webhooks" />
      {!e.enabled ? <div className="mb-4"><Notice tone="warning">This endpoint is switched off{e.disabled_reason ? `: ${e.disabled_reason}` : "."} Fix your receiver, then switch it on.</Notice></div> : null}
      <Section title="Actions"><EndpointActions endpoint={e} /></Section>
      <Section title="Settings">{cat.ok ? <WebhookForm events={cat.data.webhooks.events} endpoint={e} /> : null}</Section>
      <Section title="Deliveries" description="Newest first. Payloads are not stored in this list; failed deliveries can be retried.">
        {del.ok ? (
          <>
            <Table caption="Deliveries" head={["Event", "Status", "Attempts", "Response", "When", ""]} empty={del.data.length ? undefined : "Nothing has been sent to this endpoint yet."}>
              {del.data.map((d) => (
                <tr key={d.id}>
                  <td className="type-mono-sm">{d.event_type}</td>
                  <td><Status value={d.status} />{d.next_attempt_at && d.status === "retrying" ? <span className="type-body-sm block text-ink-muted">next {formatDateTime(d.next_attempt_at)}</span> : null}</td>
                  <td className="tabular-nums">{d.attempts}</td>
                  <td className="type-body-sm">{d.last_status_code ? `HTTP ${d.last_status_code}` : "—"}{d.last_error ? <span className="block max-w-xs text-danger">{d.last_error}</span> : null}{d.last_duration_ms ? <span className="block text-ink-muted">{d.last_duration_ms} ms</span> : null}</td>
                  <td className="whitespace-nowrap">{formatDateTime(d.created_at)}</td>
                  <td>{["failed", "abandoned", "retrying"].includes(d.status) ? <RetryButton id={d.id} /> : null}</td>
                </tr>
              ))}
            </Table>
            <Pager base={`/account/developer/webhooks/${id}`} current={q} pagination={del.meta.pagination as Pagination | undefined} />
          </>
        ) : <Unavailable detail={del.problem.detail} />}
      </Section>
    </>
  );
}

import type { Metadata } from "next";
import Link from "next/link";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { Notice } from "@/components/auth/Notice";
import { Status, Table, Unavailable } from "@/components/portal/Bits";
import { formatDateTime } from "@/lib/auth/format";
import type { Catalog, WebhookEndpoint } from "@/lib/developer/types";
import { getActiveOrg, portal } from "@/lib/portal/org";
import { DeveloperNav } from "../DeveloperNav";
import { WebhookForm } from "../DeveloperForms";

export const metadata: Metadata = { title: "Webhooks" };
export const dynamic = "force-dynamic";

export default async function Webhooks() {
  const a = await getActiveOrg();
  if (!a) return null;
  if (!a.can("api_tokens.manage")) return <Notice tone="info">Owners and administrators manage webhook endpoints.</Notice>;
  const [list, cat] = await Promise.all([portal<WebhookEndpoint[]>(a.org.id, "developer/webhooks"), portal<Catalog>(a.org.id, "developer/catalog")]);
  if (!list.ok) return <Unavailable detail={list.problem.detail} />;
  return (
    <>
      <PageHeader title="Webhooks" description="Nelsis Cloud sends a signed HTTPS request to your endpoint when something happens in this organisation. Failed deliveries are retried; endpoints that keep failing are switched off and you are told." />
      <DeveloperNav current="/webhooks" />
      <Section title="Endpoints">
        <Table caption="Webhook endpoints" head={["Endpoint", "Events", "State", "Last delivered", ""]} empty={list.data.length ? undefined : "No endpoints yet."}>
          {list.data.map((e) => (
            <tr key={e.id}>
              <td className="break-all"><span className="type-mono-sm text-ink">{e.url}</span>{e.description ? <span className="type-body-sm block text-ink-muted">{e.description}</span> : null}</td>
              <td className="type-body-sm">{e.events.join(", ")}</td>
              <td><Status value={e.enabled ? "active" : "disabled"} />{e.disabled_reason ? <span className="type-body-sm block max-w-xs text-danger">{e.disabled_reason}</span> : null}{e.consecutive_failures ? <span className="type-body-sm block text-ink-muted">{e.consecutive_failures} failed in a row</span> : null}</td>
              <td className="whitespace-nowrap">{e.last_success_at ? formatDateTime(e.last_success_at) : "—"}</td>
              <td><Link className="type-label text-primary hover:underline" href={`/account/developer/webhooks/${e.id}`}>Manage</Link></td>
            </tr>
          ))}
        </Table>
      </Section>
      <Section title="Add an endpoint" description="Use https and a public address. The signing secret is shown once; use it to verify the Nelsis-Signature header (see Code examples).">
        {cat.ok ? <WebhookForm events={cat.data.webhooks.events} /> : <Unavailable detail={cat.problem.detail} />}
      </Section>
    </>
  );
}

import type { Metadata } from "next";
import Link from "next/link";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { Notice } from "@/components/auth/Notice";
import { Table, Unavailable } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { requireStaff } from "@/lib/auth/session";
import type { Overview } from "@/lib/integrations/types";
import { IntegrationsNav } from "./IntegrationsNav";

export const metadata: Metadata = { title: "Integration center" };
export const dynamic = "force-dynamic";

function Tile({ label, value, tone }: { label: string; value: number | string; tone?: "danger" | "warning" }) {
  return <div className="rounded-lg border border-line bg-surface p-4"><dt className="type-label text-ink-muted">{label}</dt><dd className={`type-heading-lg tabular-nums ${tone === "danger" ? "text-danger" : tone === "warning" ? "text-warning" : "text-ink"}`}>{value}</dd></div>;
}

export default async function IntegrationCenter() {
  await requireStaff("integrations.view");
  const r = await backend<Overview>("/staff/integrations/overview", { auth: "staff" });
  if (!r.ok) return <Unavailable detail={r.problem.detail} />;
  const o = r.data;
  return (
    <>
      <PageHeader title="Integration center" description={`Every third-party service Nelsis Cloud talks to, in eighteen categories. Credentials are encrypted at rest and are never sent to a browser. Connections are checked every ${o.interval_minutes} minutes.`} />
      <IntegrationsNav current="" />
      {o.open_alerts > 0 ? <div className="mb-5"><Notice tone="warning">{o.open_alerts} open alert{o.open_alerts === 1 ? "" : "s"}. <Link className="underline" href="/admin/integrations/alerts">Review alerts</Link></Notice></div> : null}
      <dl className="mb-8 grid grid-cols-2 gap-3 md:grid-cols-4 xl:grid-cols-6">
        <Tile label="Connections" value={o.connections.total} />
        <Tile label="Enabled" value={o.connections.enabled} />
        <Tile label="Healthy" value={o.connections.healthy} />
        <Tile label="Degraded" value={o.connections.degraded} tone={o.connections.degraded ? "warning" : undefined} />
        <Tile label="Down" value={o.connections.down} tone={o.connections.down ? "danger" : undefined} />
        <Tile label="Never tested" value={o.connections.untested} />
        <Tile label="Errors, last 24 h" value={o.errors_24h} tone={o.errors_24h ? "warning" : undefined} />
        <Tile label="Webhooks retrying" value={o.webhooks.retrying} tone={o.webhooks.retrying ? "warning" : undefined} />
        <Tile label="Webhooks failed" value={o.webhooks.failed} tone={o.webhooks.failed ? "danger" : undefined} />
        <Tile label="Customer endpoints" value={o.webhooks.customer_endpoints} />
      </dl>
      <Section title="Categories" description="Providers marked managed elsewhere keep their credentials in their own module (for example payment gateways or hosting panels); the directory links to it and shows its status read-only.">
        <Table caption="Categories" head={["Category", "Providers", "Managed in own module", "Connections", "Enabled", "Needs attention"]}>
          {o.categories.map((c) => (
            <tr key={c.key}>
              <td><Link className="text-primary hover:underline" href={`/admin/integrations/directory?category=${c.key}`}>{c.label}</Link></td>
              <td className="tabular-nums">{c.providers}</td><td className="tabular-nums">{c.native}</td><td className="tabular-nums">{c.connections}</td><td className="tabular-nums">{c.enabled}</td>
              <td className={`tabular-nums ${c.down ? "text-danger" : c.degraded ? "text-warning" : "text-ink-muted"}`}>{c.down + c.degraded}</td>
            </tr>
          ))}
        </Table>
      </Section>
    </>
  );
}

import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { Notice } from "@/components/auth/Notice";
import { Back, KeyValues, Status, Table, Unavailable } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import type { Connection, Provider } from "@/lib/integrations/types";
import { ConnectionForm, VersionsForm } from "../../IntegrationForms";
import { IntegrationsNav } from "../../IntegrationsNav";

export const metadata: Metadata = { title: "Provider" };
export const dynamic = "force-dynamic";

export default async function ProviderPage({ params }: { params: Promise<{ slug: string }> }) {
  const me = await requireStaff("integrations.view");
  const { slug } = await params;
  const r = await backend<Omit<Provider, "connections"> & { connections: Connection[] }>(`/staff/integrations/providers/${slug}`, { auth: "staff" });
  if (!r.ok) { if (r.status === 404) notFound(); return <Unavailable detail={r.problem.detail} />; }
  const p = r.data;
  const prov: Provider = { ...p, connections: p.connections.length };
  const manage = me.permissions.includes("integrations.manage");
  return (
    <>
      <Back href="/admin/integrations/directory" label="Provider directory" />
      <PageHeader title={p.name} description={p.description ?? p.category_label} />
      <IntegrationsNav current="/directory" />
      {p.linked ? (
        <Section title="Managed in its own module">
          <Notice tone="info">{p.linked.note} <Link className="underline" href={p.linked.path}>Open {p.linked.module}</Link></Notice>
          {p.native_status ? <div className="mt-4"><KeyValues items={[["Configured", String(p.native_status.configured)], ["Enabled", String(p.native_status.enabled)], ["Last check", p.native_status.checked_at ? formatDateTime(p.native_status.checked_at) : "Never"], ["Result", p.native_status.healthy === null ? "Not checked" : p.native_status.healthy ? "Healthy" : "Failing"]]} /></div> : null}
        </Section>
      ) : null}
      <Section title="Definition">
        <KeyValues items={[
          ["Category", p.category_label], ["Authentication", p.auth_style], ["Base URL", <span key="b" className="type-mono-sm break-all">{p.base_url ?? "Set per connection"}</span>],
          ["Default API version", p.default_version ?? "Not versioned"], ["Health check", p.health ? <span key="h" className="type-mono-sm">{p.health.method} {p.health.path}</span> : "None defined"],
          ["Capabilities", p.capabilities.length ? p.capabilities.join(", ") : "None listed"], ["Capability probes", p.probes.length ? p.probes.join(", ") : "None"],
          ["Documentation", p.docs_url ? <a key="d" className="text-primary hover:underline" href={p.docs_url} rel="noreferrer noopener" target="_blank">{p.docs_url}</a> : "—"],
        ]} />
        <h3 className="type-heading-sm mb-2 mt-6 text-ink">Versions</h3>
        <Table caption="API versions" head={["Version", "Status", "Note"]} empty="No versions recorded.">
          {p.versions.map((v) => <tr key={v.version}><td className="type-mono-sm">{v.version}</td><td><Status value={v.status} /></td><td>{v.note ?? ""}</td></tr>)}
        </Table>
      </Section>
      {manage && !p.linked ? <Section title="Edit definition"><VersionsForm provider={prov} /></Section> : null}
      <Section title="Connections">
        <Table caption="Connections" head={["Label", "Environment", "Status", "Last tested", ""]} empty="No connections for this provider.">
          {p.connections.map((c) => <tr key={c.id}><td>{c.label}</td><td>{c.environment}</td><td><Status value={c.enabled ? c.status : "disabled"} /></td><td className="whitespace-nowrap">{c.last_tested_at ? formatDateTime(c.last_tested_at) : "Never"}</td><td><Link className="type-label text-primary hover:underline" href={`/admin/integrations/connections/${c.id}`}>Open</Link></td></tr>)}
        </Table>
      </Section>
      {manage && !p.linked && p.fields.length ? <Section title="New connection" description="Start on sandbox. A production connection stays off until it passes a test."><ConnectionForm provider={prov} /></Section> : null}
    </>
  );
}

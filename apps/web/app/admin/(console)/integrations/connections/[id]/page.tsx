import type { Metadata } from "next";
import { notFound } from "next/navigation";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { Back, KeyValues, Status, Table, Unavailable } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import type { Connection, Provider } from "@/lib/integrations/types";
import { ConnectionActions, ConnectionForm, TestPanel } from "../../IntegrationForms";
import { IntegrationsNav } from "../../IntegrationsNav";

export const metadata: Metadata = { title: "Connection" };
export const dynamic = "force-dynamic";

export default async function ConnectionPage({ params }: { params: Promise<{ id: string }> }) {
  const me = await requireStaff("integrations.view");
  const { id } = await params;
  const r = await backend<Connection>(`/staff/integrations/connections/${id}`, { auth: "staff" });
  if (!r.ok) { if (r.status === 404) notFound(); return <Unavailable detail={r.problem.detail} />; }
  const c = r.data;
  const pr = await backend<Provider>(`/staff/integrations/providers/${c.provider.slug}`, { auth: "staff" });
  if (!pr.ok) return <Unavailable detail={pr.problem.detail} />;
  const manage = me.permissions.includes("integrations.manage");
  const h = c.health;
  return (
    <>
      <Back href="/admin/integrations/connections" label="Connections" />
      <PageHeader title={`${c.provider.name}: ${c.label}`} description={`${c.environment === "production" ? "Production" : "Sandbox"} connection. Credentials are encrypted and cannot be viewed again; to change them, enter new values below.`} />
      <IntegrationsNav current="/connections" />
      <Section title="Status">
        <KeyValues items={[
          ["State", <Status key="s" value={c.enabled ? "active" : "disabled"} />], ["Health", <Status key="h" value={c.status} />],
          ["Last test", c.last_tested_at ? `${formatDateTime(c.last_tested_at)}: ${c.last_test_ok ? "passed" : "failed"}${c.last_test_ms ? ` (${c.last_test_ms} ms)` : ""}` : "Never tested"], ["Message", c.last_test_message ?? "—"],
          ["API version", c.api_version ?? "Provider default"], ["Version status", c.version_status ?? "—"], ["Credentials last changed", c.credentials_updated_at ? formatDateTime(c.credentials_updated_at) : "Never"],
          ["Detected capabilities", c.capabilities_detected ? Object.entries(c.capabilities_detected).map(([k, v]) => `${k}: ${v ? "yes" : "no"}`).join(", ") : "Not detected yet"],
          ["Credentials", <span key="cr">{(c.credentials ?? []).map((x) => `${x.label}: ${x.set ? "set" : "not set"}`).join(" · ")}</span>],
        ]} />
        {manage ? <div className="mt-5"><TestPanel connection={c} canDetect={pr.data.probes.length > 0} /></div> : null}
        {manage ? <div className="mt-4"><ConnectionActions connection={c} /></div> : null}
      </Section>
      {h ? (
        <Section title="Health monitoring" description="Recent automatic checks. Three failures in a row mark the connection down and raise an alert.">
          <KeyValues items={[["Checks recorded", String(h.checks)], ["Uptime", h.uptime_percent === null ? "—" : `${h.uptime_percent}%`], ["Average response", h.avg_ms === null ? "—" : `${h.avg_ms} ms`]]} />
          <div className="mt-4"><Table caption="Recent checks" head={["When", "Result", "HTTP", "Time", "Message"]} empty="No checks yet. Enable the connection and they start automatically.">
            {(c.checks ?? []).map((k, i) => <tr key={i}><td className="whitespace-nowrap">{k.checked_at ? formatDateTime(k.checked_at) : "—"}</td><td><Status value={k.ok ? "healthy" : "down"} /></td><td className="tabular-nums">{k.status_code ?? "—"}</td><td className="tabular-nums">{k.latency_ms ?? "—"} ms</td><td className="type-body-sm">{k.message ?? ""}</td></tr>)}
          </Table></div>
        </Section>
      ) : null}
      <Section title="Receiving webhooks from this provider" description="Generic receiver: it verifies an HMAC-SHA256 signature of the raw body in X-Nelsis-Signature and records the event in the logs. It does not trigger any action, and it does not understand provider-specific signature schemes.">
        <p className="type-mono-sm break-all text-ink">{c.inbound_url}</p>
      </Section>
      {manage ? <Section title="Edit connection"><ConnectionForm provider={pr.data} connection={c} /></Section> : null}
    </>
  );
}

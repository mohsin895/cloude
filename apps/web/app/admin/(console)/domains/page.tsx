import type { Metadata } from "next";
import Link from "next/link";
import { Badge } from "@nelsis/ui";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { ActionButton, EntityForm } from "@/components/admin/EntityForm";
import { DomainsNav } from "@/components/admin/DomainsNav";
import { WebhookUrl } from "@/components/admin/DomainsParts";
import { Table } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import { ADAPTER_LABEL, FEATURE_LABEL, type Overview, type Registrar } from "@/lib/domains/staff";

export const metadata: Metadata = { title: "Domains and DNS" };
export const dynamic = "force-dynamic";

export default async function DomainsRegistrars() {
  const me = await requireStaff("services.view");
  const [res, ov] = await Promise.all([backend<Registrar[]>("/staff/domains/registrars", { auth: "staff" }), backend<Overview>("/staff/domains/overview", { auth: "staff" })]);
  const manage = me.permissions.includes("providers.manage");
  const o = ov.ok ? ov.data : null;
  return (
    <>
      <PageHeader title="Domains and DNS" description="Registrar accounts the domain system talks to. A domain is only reported available, registered or renewed after the registrar confirms it. Credentials are encrypted and never shown again." />
      <DomainsNav active="/admin/domains" />
      {o ? (
        <p className="type-body-md mb-6 flex flex-wrap gap-x-6 gap-y-1 text-ink-muted" data-testid="domains-overview">
          <span><strong className="text-ink">{Object.values(o.domains).reduce((a, b) => a + b, 0)}</strong> domains</span>
          <span><strong className="text-ink">{o.expiring_30d}</strong> expiring within 30 days</span>
          <Link href="/admin/domains/operations?status=needs_review" className={o.operations_attention ? "text-warning underline" : ""}><strong>{o.operations_attention}</strong> operations need attention</Link>
          <span><strong className="text-ink">{o.with_sync_error}</strong> with a sync error</span>
          {o.unrouted_tlds ? <Link href="/admin/domains/tlds" className="text-warning underline"><strong>{o.unrouted_tlds}</strong> active extensions have no registrar</Link> : null}
        </p>
      ) : null}
      {!res.ok ? <p className="text-danger">{res.problem.detail}</p> : (
        <Section title="Registrar accounts">
          <Table caption="Registrar accounts" head={["Account", "Registrar", "Coverage", "Last check", "Status", ""]} empty={res.data.length ? undefined : "No registrar accounts yet. Add one below."}>
            {res.data.map((a) => (
              <tr key={a.id} data-testid="registrar-account">
                <td><span className="type-label">{a.label}</span><span className="type-body-sm block text-ink-muted">{a.endpoint ?? "Registrar default address"} · {a.requests_per_minute}/min</span></td>
                <td>{ADAPTER_LABEL[a.adapter] ?? a.adapter}<span className="type-body-sm block text-ink-muted">Credentials set: {a.credentials_set.join(", ") || "none"}</span></td>
                <td className="tabular-nums">{a.tlds} extensions · {a.domains} domains
                  <span className="type-body-sm block text-ink-muted">{a.features.map((f) => FEATURE_LABEL[f] ?? f).join(", ")}</span></td>
                <td>{a.last_check_ok === null ? "Never" : <Badge tone={a.last_check_ok ? "success" : "danger"}>{a.last_check_ok ? "Passed" : "Failed"}</Badge>}
                  {a.last_health_at ? <span className="type-body-sm block text-ink-muted">{formatDateTime(a.last_health_at)}</span> : null}{a.last_health_message && !a.last_check_ok ? <span className="type-body-sm block text-danger">{a.last_health_message}</span> : null}
                  {a.rate_limited_until ? <span className="type-body-sm block text-warning">Rate limited until {formatDateTime(a.rate_limited_until)}</span> : null}</td>
                <td><Badge tone={a.status === "active" ? "success" : "neutral"} dot>{a.status}</Badge></td>
                <td>{manage ? <span className="flex flex-col items-start gap-2"><span className="flex flex-wrap gap-2"><ActionButton area="domains" path={`registrars/${a.id}/verify`} label="Test connection" variant="secondary" />
                  <ActionButton area="domains" path={`registrars/${a.id}`} method="PATCH" body={{ status: a.status === "active" ? "disabled" : "active" }} label={a.status === "active" ? "Disable" : "Enable"} confirm={a.status === "active" ? "Disable this account? New registrations and renewals will stop using it." : undefined} /></span>
                  <WebhookUrl accountId={a.id} configured={a.webhook_configured} /></span> : null}</td>
              </tr>
            ))}
          </Table>
        </Section>
      )}
      {manage ? (
        <Section title="Add a registrar account" description="DNSimple needs an API access token (an account token is best) and the numeric account id. Use a dedicated token, and test the connection before routing any extension to it.">
          <EntityForm area="domains" path="registrars" method="POST" submitLabel="Add account" resetOnSave initial={{ adapter: "dnsimple", requests_per_minute: 60, verify_tls: true }} fields={[
            { name: "label", label: "Label", type: "text", required: true, width: "third" },
            { name: "adapter", label: "Registrar", type: "select", required: true, options: Object.entries(ADAPTER_LABEL).map(([value, label]) => ({ value, label })), width: "third" },
            { name: "endpoint", label: "API address", type: "text", placeholder: "api.sandbox.dnsimple.com (blank for production)", hint: "Host only; HTTPS is always used. Use the sandbox host to test.", width: "third" },
            { name: "credentials.api_token", label: "API token", type: "text", required: true, width: "third" },
            { name: "credentials.account_id", label: "Account id", type: "text", required: true, width: "third" },
            { name: "requests_per_minute", label: "Requests per minute", type: "number", hint: "Our own ceiling, kept below the registrar’s.", width: "third" },
            { name: "verify_tls", label: "Verify the TLS certificate", type: "checkbox", width: "third" },
          ]} />
        </Section>
      ) : null}
    </>
  );
}

import type { Metadata } from "next";
import Link from "next/link";
import { Badge, Button } from "@nelsis/ui";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { Table } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDate, formatDateTime } from "@/lib/auth/format";
import type { OrgApiToken, OrgRoleCatalog } from "@/lib/auth/types";
import { getActiveOrg } from "@/lib/portal/org";
import { revokeApiTokenAction } from "../actions";
import { ApiTokenForm } from "../organizations/[id]/OrgForms";

export const metadata: Metadata = { title: "API" };

const NOT_GRANTABLE = ["members.manage", "ownership.transfer", "org.delete", "api_tokens.manage"];
const ENDPOINTS: [string, string, string][] = [
  ["GET", "/dashboard", "Overview figures (sections follow the token’s scopes)"],
  ["GET", "/services", "Services · filters: type, status[], search, location; sort; ?format=csv"],
  ["GET", "/services/{id}", "Service details, IP addresses, recent operations"],
  ["GET", "/services/{id}/usage", "Usage series · metric, range=24h|7d|30d"],
  ["POST", "/services/{id}/actions", "Queue a power operation · {\"operation\":\"start|stop|reboot\"}"],
  ["GET", "/domains", "Domains · filters: status, tld, expiring_within, auto_renew"],
  ["GET / POST / PATCH / DELETE", "/dns/zones/{zone}/records", "DNS records"],
  ["GET", "/billing/invoices", "Invoices · status, from, to, search; ?format=csv"],
  ["GET", "/billing/payments", "Payments"],
  ["GET", "/support/tickets", "Support tickets"],
];

export default async function ApiPage() {
  const active = await getActiveOrg();
  if (!active) return null;
  const id = active.org.id;
  const manage = active.can("api_tokens.manage");
  const [tokens, catalog] = await Promise.all([
    manage ? backend<OrgApiToken[]>(`/organizations/${id}/api-tokens`, { auth: "customer" }) : null,
    backend<OrgRoleCatalog>("/organizations/roles", { auth: "customer" }),
  ]);
  const base = `${(process.env.NELSIS_PUBLIC_API_URL || process.env.NELSIS_API_URL || "").replace(/\/+$/, "")}/api/v1/organizations/${id}`;

  return (
    <>
      <PageHeader title="API" description={<>Automate your infrastructure with the same API this portal uses. Tokens belong to this organisation, carry only the permissions you choose and always expire. See the <Link className="text-primary hover:underline" href="/account/developer">developer portal</Link> for the reference, OAuth, webhooks, sandbox and usage.</>} />
      {manage ? (
        <Section title="API tokens">
          {tokens?.ok && tokens.data.length ? (
            <div className="mb-6">
              <Table caption="API tokens" head={["Name", "Scopes", "Limits", "Expires", "Last used", ""]}>
                {tokens.data.map((t) => (
                  <tr key={t.id}>
                    <td className="type-label text-ink">{t.name}{t.expired ? <Badge tone="warning" className="ml-2">Expired</Badge> : null}<span className="type-body-sm block text-ink-muted">by {t.created_by ?? "—"}</span></td>
                    <td className="type-body-sm">{t.scopes.join(", ")}</td>
                    <td className="type-body-sm whitespace-nowrap">{t.environment === "sandbox" ? <Badge tone="info">Sandbox</Badge> : "Live"}<span className="block text-ink-muted">{t.rate_limit_per_minute ? `${t.rate_limit_per_minute}/min` : "Default rate"}{t.ip_allowlist.length ? ` · ${t.ip_allowlist.length} IP rule(s)` : ""}</span></td>
                    <td className="whitespace-nowrap">{formatDate(t.expires_at)}</td>
                    <td className="whitespace-nowrap">{formatDateTime(t.last_used_at)}</td>
                    <td><form action={revokeApiTokenAction}><input type="hidden" name="org" value={id} /><input type="hidden" name="token" value={t.id} /><Button type="submit" size="sm" variant="ghost" className="text-danger">Revoke</Button></form></td>
                  </tr>
                ))}
              </Table>
            </div>
          ) : <p className="type-body-md mb-6 text-ink-muted">No tokens yet.</p>}
          <ApiTokenForm orgId={id} grantable={active.org.permissions.filter((p) => !NOT_GRANTABLE.includes(p))} labels={catalog.ok ? catalog.data.permissions : {}} />
        </Section>
      ) : (
        <Section title="API tokens"><p className="type-body-md text-ink-muted">Owners and administrators create API tokens for this organisation.</p></Section>
      )}
      <Section title="Getting started" description="Send the token as a bearer token. Responses are JSON with data and meta; errors follow RFC 9457 with a stable code.">
        <pre className="type-mono-sm overflow-x-auto rounded-md bg-surface-sunken p-4 text-ink">{`curl -H "Authorization: Bearer <token>" \\
     -H "Accept: application/json" \\
     ${base}/services?type=vps`}</pre>
        <p className="type-body-sm mt-3 text-ink-muted">Money is returned as integer minor units with a currency code (amount_minor: 145000, currency: &quot;BDT&quot; is ৳1,450.00). Times are ISO 8601.</p>
        <div className="mt-6">
          <Table caption="Endpoints" head={["Method", "Path", "What it does"]}>
            {ENDPOINTS.map(([m, p, d]) => <tr key={m + p}><td className="type-mono-sm whitespace-nowrap">{m}</td><td className="type-mono-sm whitespace-nowrap">{p}</td><td>{d}</td></tr>)}
          </Table>
        </div>
      </Section>
    </>
  );
}

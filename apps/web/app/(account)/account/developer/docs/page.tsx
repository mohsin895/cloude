import type { Metadata } from "next";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { Table, Unavailable } from "@/components/portal/Bits";
import { getActiveOrg, portal } from "@/lib/portal/org";
import type { Catalog } from "@/lib/developer/types";
import { DeveloperNav } from "../DeveloperNav";

export const metadata: Metadata = { title: "API reference" };
export const dynamic = "force-dynamic";

export default async function Docs() {
  const a = await getActiveOrg();
  if (!a) return null;
  const r = await portal<Catalog>(a.org.id, "developer/catalog");
  if (!r.ok) return <Unavailable detail={r.problem.detail} />;
  const c = r.data;
  const base = `${c.base_url}/organizations/${a.org.id}`;
  return (
    <>
      <PageHeader title="API reference" description={`Generated from the live API. Version ${c.version}. Money is returned as a decimal string or as integer minor units with a currency code, never as a floating-point number.`} />
      <DeveloperNav current="/docs" />
      <Section title="Base URL"><code className="type-mono-sm block break-all rounded-md bg-surface-sunken p-3">{base}</code><p className="type-body-sm mt-2 text-ink-muted">Sandbox: <code className="type-mono-sm">{c.sandbox_base_url}/organizations/{a.org.id}</code></p></Section>
      <Section title="Authentication">
        <dl className="type-body-md grid gap-3"><div><dt className="type-label text-ink">API keys</dt><dd className="text-ink-muted">{c.authentication.api_key}</dd></div><div><dt className="type-label text-ink">OAuth 2.0</dt><dd className="text-ink-muted">{c.authentication.oauth}</dd></div><div><dt className="type-label text-ink">Sandbox keys</dt><dd className="text-ink-muted">{c.authentication.sandbox}</dd></div></dl>
        <div className="mt-4"><Table caption="OAuth endpoints" head={["Method", "Path", "Purpose"]}>
          <tr><td className="type-mono-sm">GET</td><td className="type-mono-sm">/account/developer/oauth/authorize</td><td>Consent screen. Query: client_id, redirect_uri, scope (space separated), state, code_challenge, code_challenge_method=S256</td></tr>
          <tr><td className="type-mono-sm">POST</td><td className="type-mono-sm">/api/v1/oauth/token</td><td>grant_type=authorization_code (code, redirect_uri, code_verifier) or refresh_token. Refresh tokens rotate; reusing one revokes the grant.</td></tr>
          <tr><td className="type-mono-sm">POST</td><td className="type-mono-sm">/api/v1/oauth/revoke</td><td>Revoke an access or refresh token (RFC 7009)</td></tr>
        </Table></div>
      </Section>
      <Section title="Scopes" description="A key or application can hold only permissions its creator has, and never the ones that manage people, ownership or keys.">
        <Table caption="Scopes" head={["Scope", "Grants"]}>{c.scopes.map((s) => <tr key={s.scope}><td className="type-mono-sm">{s.scope}</td><td>{s.description}</td></tr>)}</Table>
      </Section>
      <Section title="Rate limits">
        <p className="type-body-md text-ink-muted">Each key is limited per minute: {c.rate_limits.default_per_minute} by default, up to {c.rate_limits.max_per_minute} when you set it. Every response carries <code className="type-mono-sm">{c.rate_limits.headers.join("</code>, <code className=\"type-mono-sm\">")}</code>.</p>
      </Section>
      <Section title="Errors"><p className="type-body-md text-ink-muted">{c.errors}</p></Section>
      <Section title="Endpoints" description={`${c.endpoints.length} routes under ${base}. Which scopes a route needs is returned in its 403 error.`}>
        <Table caption="Endpoints" head={["Method", "Path"]}>{c.endpoints.map((e) => <tr key={e.method + e.path}><td className="type-mono-sm">{e.method}</td><td className="type-mono-sm break-all">{e.path.replace("/organizations/{organization}", "")}</td></tr>)}</Table>
      </Section>
      <Section title="Webhooks">
        <dl className="type-body-md grid gap-3"><div><dt className="type-label text-ink">Signature</dt><dd className="text-ink-muted">{c.webhooks.signature}</dd></div><div><dt className="type-label text-ink">Headers</dt><dd className="type-mono-sm text-ink-muted">{c.webhooks.headers.join(" · ")}</dd></div><div><dt className="type-label text-ink">Delivery and retries</dt><dd className="text-ink-muted">{c.webhooks.retries}</dd></div></dl>
        <div className="mt-4"><Table caption="Webhook events" head={["Event", "Sent when"]}>{c.webhooks.events.map((e) => <tr key={e.type}><td className="type-mono-sm">{e.type}</td><td>{e.description}</td></tr>)}</Table></div>
      </Section>
    </>
  );
}

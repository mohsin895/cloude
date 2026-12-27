import type { Metadata } from "next";
import Link from "next/link";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { StatCard } from "@nelsis/ui";
import { Notice } from "@/components/auth/Notice";
import { Unavailable } from "@/components/portal/Bits";
import { getActiveOrg, portal } from "@/lib/portal/org";
import type { DevOverview } from "@/lib/developer/types";
import { DeveloperNav } from "./DeveloperNav";

export const metadata: Metadata = { title: "Developer portal" };
export const dynamic = "force-dynamic";

export default async function DeveloperHome() {
  const a = await getActiveOrg();
  if (!a) return null;
  if (!a.can("api_tokens.manage")) return (<><PageHeader title="Developer portal" description="Build on Nelsis Cloud with API keys, OAuth applications and webhooks." /><Notice tone="info">Owners and administrators manage developer access for this organisation.</Notice></>);
  const r = await portal<DevOverview>(a.org.id, "developer/overview");
  if (!r.ok) return <Unavailable detail={r.problem.detail} />;
  const o = r.data;
  const card = (title: string, body: string, href: string, cta: string) => <div className="rounded-lg border border-line bg-surface p-5"><h3 className="type-heading-sm text-ink">{title}</h3><p className="type-body-sm mt-2 text-ink-muted">{body}</p><Link href={href} className="type-label mt-3 inline-block text-primary hover:underline">{cta}</Link></div>;
  return (
    <>
      <PageHeader title="Developer portal" description="Everything for building on Nelsis Cloud: documentation, scoped API keys, OAuth applications, signed webhooks, a sandbox, and a record of every request your keys make." />
      <DeveloperNav current="" />
      <div className="mb-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <StatCard label="Requests, last 24 h" value={String(o.requests_24h)} />
        <StatCard label="Server errors" value={String(o.errors_24h)} />
        <StatCard label="Rate limited" value={String(o.rate_limited_24h)} />
        <StatCard label="Webhook endpoints" value={String(o.webhook_endpoints)} />
      </div>
      <div className="grid gap-4 md:grid-cols-2 lg:grid-cols-3">
        {card("API keys", `${o.keys.live} live and ${o.keys.sandbox} sandbox key(s). Each has its own scopes, expiry, rate limit (default ${o.default_rate_limit}/min) and optional IP allow-list.`, "/account/api", "Manage keys")}
        {card("OAuth applications", o.oauth_enabled ? `${o.oauth_apps} application(s). Authorization code with PKCE; people approve exactly the scopes an app asks for.` : "OAuth is switched off by the platform.", "/account/developer/oauth", "Manage applications")}
        {card("Webhooks", "Signed, retried deliveries for orders, invoices and tickets, with a log of every attempt.", "/account/developer/webhooks", "Manage endpoints")}
        {card("Sandbox", o.sandbox_enabled ? "Sample data and simulated failures with a sandbox key. Nothing real is touched." : "The sandbox is switched off by the platform.", "/account/developer/sandbox", "Open the sandbox guide")}
        {card("API reference", "Every endpoint, scope, error format and rate limit, generated from the live API.", "/account/developer/docs", "Read the reference")}
        {card("Request logs", "Method, route, status and timing of every key request. Bodies and secrets are never recorded.", "/account/developer/logs", "Open logs")}
      </div>
      <Section title="Security" description="What protects your keys">
        <ul className="type-body-md list-disc space-y-1 pl-5 text-ink-muted"><li>Keys and secrets are shown once and stored only as hashes or encrypted. Nobody at Nelsis can read them back.</li><li>Keys can never manage members, ownership or other keys.</li><li>Changing keys, applications and webhooks needs a signed-in session, not a key.</li></ul>
      </Section>
    </>
  );
}

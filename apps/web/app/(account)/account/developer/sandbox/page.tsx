import type { Metadata } from "next";
import Link from "next/link";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { Notice } from "@/components/auth/Notice";
import { Table } from "@/components/portal/Bits";
import { getActiveOrg, portal } from "@/lib/portal/org";
import type { DevOverview } from "@/lib/developer/types";
import { DeveloperNav } from "../DeveloperNav";
import { CopyBlock } from "../examples/CopyBlock";

export const metadata: Metadata = { title: "Sandbox" };
export const dynamic = "force-dynamic";

export default async function Sandbox() {
  const a = await getActiveOrg();
  if (!a) return null;
  const o = a.can("api_tokens.manage") ? await portal<DevOverview>(a.org.id, "developer/overview") : null;
  const base = `${(process.env.NELSIS_PUBLIC_API_URL || process.env.NELSIS_API_URL || "").replace(/\/+$/, "")}/api/v1/sandbox/organizations/${a.org.id}`;
  return (
    <>
      <PageHeader title="Sandbox" description="Build and test an integration against fixed sample data. Nothing real is read, created or charged." />
      <DeveloperNav current="/sandbox" />
      {o?.ok && !o.data.sandbox_enabled ? <Notice tone="warning">The sandbox is switched off by the platform right now.</Notice> : null}
      <Section title="How it works">
        <ol className="type-body-md list-decimal space-y-2 pl-5 text-ink-muted">
          <li>Create a key and choose <strong>Sandbox</strong> as its environment on the <Link className="text-primary hover:underline" href="/account/api">API keys page</Link>. Sandbox keys start with <code className="type-mono-sm">ncl_sbx_</code>.</li>
          <li>Call the sandbox URL below. The same scope rules, rate limits and request logs apply as for live keys.</li>
          <li>A sandbox key is refused on the live API, and a live key is refused here, so a test can never touch real data.</li>
        </ol>
      </Section>
      <Section title="What you can call">
        <Table caption="Sandbox endpoints" head={["Method", "Path", "Scope", "Returns"]}>
          <tr><td className="type-mono-sm">GET</td><td className="type-mono-sm">/dashboard</td><td>org.view</td><td>Sample overview</td></tr>
          <tr><td className="type-mono-sm">GET</td><td className="type-mono-sm">/services, /services/sbx_svc_0001</td><td>services.view</td><td>Three sample services</td></tr>
          <tr><td className="type-mono-sm">GET</td><td className="type-mono-sm">/billing/invoices, /billing/invoices/sbx_inv_0001</td><td>billing.view</td><td>Two sample invoices</td></tr>
          <tr><td className="type-mono-sm">GET</td><td className="type-mono-sm">/domains</td><td>services.view</td><td>Two sample domains</td></tr>
          <tr><td className="type-mono-sm">POST</td><td className="type-mono-sm">/orders</td><td>services.manage</td><td>A simulated order. Body: product, optional simulate=success|payment_failed|out_of_stock</td></tr>
        </Table>
        <p className="type-body-sm mt-3 text-ink-muted">Every response includes <code className="type-mono-sm">meta.sandbox: true</code>. Sample ids start with <code className="type-mono-sm">sbx_</code>. Webhooks are not sent from the sandbox; use “Send test event” on an endpoint to try your receiver.</p>
      </Section>
      <Section title="Try it"><CopyBlock title="List sample services" language="bash" code={`curl -H "Authorization: Bearer $NELSIS_SANDBOX_KEY" \\\n  ${base}/services`} /></Section>
    </>
  );
}

import type { Metadata } from "next";
import Link from "next/link";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { Table, Unavailable } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { requireStaff } from "@/lib/auth/session";
import type { DevUsage } from "@/lib/integrations/types";
import { IntegrationsNav } from "../IntegrationsNav";

export const metadata: Metadata = { title: "Developer platform usage" };
export const dynamic = "force-dynamic";

export default async function DeveloperUsage({ searchParams }: { searchParams: Promise<Record<string, string>> }) {
  await requireStaff("developer.view");
  const q = await searchParams;
  const days = [7, 30, 90].includes(Number(q.days)) ? Number(q.days) : 7;
  const r = await backend<DevUsage>(`/staff/integrations/developer/usage?days=${days}`, { auth: "staff" });
  if (!r.ok) return <Unavailable detail={r.problem.detail} />;
  const u = r.data;
  const max = Math.max(1, ...u.daily.map((d) => d.requests));
  return (
    <>
      <PageHeader title="Developer platform usage" description="Customer API keys and OAuth applications across all organisations, counted from the request log. Request bodies, queries and tokens are never recorded." />
      <IntegrationsNav current="/developer" />
      <nav aria-label="Period" className="mb-5 flex gap-2">{[7, 30, 90].map((d) => <Link key={d} href={`/admin/integrations/developer?days=${d}`} aria-current={d === days ? "page" : undefined} className={`type-label rounded-md border px-3 py-1 ${d === days ? "border-primary bg-primary-soft text-ink" : "border-line text-ink-muted hover:text-ink"}`}>{d} days</Link>)}</nav>
      <dl className="mb-6 grid grid-cols-2 gap-3 md:grid-cols-4">
        {[["Requests", u.total], ["Server errors", u.errors], ["Rate limited", u.rate_limited], ["Sandbox requests", u.sandbox_requests], ["OAuth requests", u.oauth_requests], ["OAuth apps", u.oauth_apps], ["Customer webhook endpoints", u.customer_webhook_endpoints]].map(([l, v]) => <div key={l as string} className="rounded-lg border border-line bg-surface p-4"><dt className="type-label text-ink-muted">{l}</dt><dd className="type-heading-lg tabular-nums text-ink">{v}</dd></div>)}
      </dl>
      <Section title="Requests per day">
        {u.daily.length ? <div role="img" aria-label={`Requests per day over ${days} days. Highest day: ${max}.`} className="flex h-40 items-end gap-1 rounded-lg border border-line bg-surface p-4">{u.daily.map((d) => <div key={d.day} title={`${d.day}: ${d.requests} requests, ${d.errors} server errors, ${d.rate_limited} rate limited`} className="flex-1 rounded-t bg-primary" style={{ height: `${Math.max(2, (d.requests / max) * 100)}%` }} />)}</div> : <p className="type-body-md text-ink-muted">No requests in this period.</p>}
      </Section>
      <Section title="Busiest organisations">
        <Table caption="Top organisations" head={["Organisation", "Requests", "Server errors", "Rate limited"]} empty="No data.">{u.top_organizations.map((o) => <tr key={o.organization}><td>{o.organization}</td><td className="tabular-nums">{o.requests}</td><td className="tabular-nums">{o.errors}</td><td className="tabular-nums">{o.rate_limited}</td></tr>)}</Table>
      </Section>
    </>
  );
}

import type { Metadata } from "next";
import Link from "next/link";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { Notice } from "@/components/auth/Notice";
import { Table, Unavailable } from "@/components/portal/Bits";
import { formatDateTime } from "@/lib/auth/format";
import type { Usage } from "@/lib/developer/types";
import { getActiveOrg, portal } from "@/lib/portal/org";
import { DeveloperNav } from "../DeveloperNav";

export const metadata: Metadata = { title: "API usage" };
export const dynamic = "force-dynamic";

export default async function UsagePage({ searchParams }: { searchParams: Promise<Record<string, string>> }) {
  const q = await searchParams;
  const days = [7, 14, 30, 90].includes(Number(q.days)) ? Number(q.days) : 14;
  const a = await getActiveOrg();
  if (!a) return null;
  if (!a.can("api_tokens.manage")) return <Notice tone="info">Owners and administrators can see API usage.</Notice>;
  const r = await portal<Usage>(a.org.id, "developer/usage", { query: { days } });
  if (!r.ok) return <Unavailable detail={r.problem.detail} />;
  const u = r.data;
  const max = Math.max(1, ...u.daily.map((d) => d.requests));
  return (
    <>
      <PageHeader title="API usage" description="Requests made with your API keys and OAuth applications. Counted from the request log, never estimated." />
      <DeveloperNav current="/usage" />
      <nav aria-label="Period" className="mb-5 flex gap-2">{[7, 14, 30, 90].map((d) => <Link key={d} href={`/account/developer/usage?days=${d}`} aria-current={d === days ? "page" : undefined} className={`type-label rounded-md border px-3 py-1 ${d === days ? "border-primary bg-primary-soft text-ink" : "border-line text-ink-muted hover:text-ink"}`}>{d} days</Link>)}</nav>
      <dl className="mb-6 grid gap-4 sm:grid-cols-3">
        <div className="rounded-lg border border-line bg-surface p-4"><dt className="type-label text-ink-muted">Requests</dt><dd className="type-heading-lg tabular-nums text-ink">{u.total}</dd></div>
        <div className="rounded-lg border border-line bg-surface p-4"><dt className="type-label text-ink-muted">Server errors (5xx)</dt><dd className="type-heading-lg tabular-nums text-ink">{u.errors}</dd></div>
        <div className="rounded-lg border border-line bg-surface p-4"><dt className="type-label text-ink-muted">Rate limited (429)</dt><dd className="type-heading-lg tabular-nums text-ink">{u.rate_limited}</dd></div>
      </dl>
      <Section title="Requests per day">
        {u.daily.length ? (
          <div role="img" aria-label={`Requests per day over ${days} days. Highest day: ${max}.`} className="flex h-40 items-end gap-1 rounded-lg border border-line bg-surface p-4">
            {u.daily.map((d) => <div key={d.day} title={`${d.day}: ${d.requests} requests, ${d.errors} server errors, ${d.rate_limited} rate limited`} className="flex-1 rounded-t bg-primary" style={{ height: `${Math.max(2, (d.requests / max) * 100)}%` }} />)}
          </div>
        ) : <p className="type-body-md text-ink-muted">No requests in this period.</p>}
        <div className="mt-4"><Table caption="Daily usage" head={["Day", "Requests", "Client errors", "Server errors", "Rate limited", "Avg time"]} empty={u.daily.length ? undefined : "No data."}>
          {[...u.daily].reverse().map((d) => <tr key={d.day}><td>{d.day}</td><td className="tabular-nums">{d.requests}</td><td className="tabular-nums">{d.client_errors}</td><td className="tabular-nums">{d.errors}</td><td className="tabular-nums">{d.rate_limited}</td><td className="tabular-nums">{d.avg_ms} ms</td></tr>)}
        </Table></div>
      </Section>
      <Section title="Busiest routes"><Table caption="Top routes" head={["Method", "Route", "Requests", "Errors", "Avg time"]} empty={u.top_routes.length ? undefined : "No data."}>{u.top_routes.map((t) => <tr key={t.method + t.route}><td className="type-mono-sm">{t.method}</td><td className="type-mono-sm break-all">{t.route}</td><td className="tabular-nums">{t.requests}</td><td className="tabular-nums">{t.errors}</td><td className="tabular-nums">{t.avg_ms} ms</td></tr>)}</Table></Section>
      <Section title="By key"><Table caption="Usage by key" head={["Key", "Type", "Environment", "Requests", "Last used"]} empty={u.keys.length ? undefined : "No data."}>{u.keys.map((k, i) => <tr key={i}><td>{k.name}</td><td>{k.kind === "oauth" ? "OAuth" : "API key"}</td><td>{k.environment}</td><td className="tabular-nums">{k.requests}</td><td className="whitespace-nowrap">{formatDateTime(k.last_used)}</td></tr>)}</Table></Section>
    </>
  );
}

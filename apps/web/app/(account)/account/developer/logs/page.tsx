import type { Metadata } from "next";
import { PageHeader } from "@/components/auth/PageHeader";
import { Notice } from "@/components/auth/Notice";
import { Pager, Table, Unavailable } from "@/components/portal/Bits";
import { formatDateTime } from "@/lib/auth/format";
import type { ApiLog, Pagination } from "@/lib/developer/types";
import { getActiveOrg, portal } from "@/lib/portal/org";
import { DeveloperNav } from "../DeveloperNav";

export const metadata: Metadata = { title: "API request logs" };
export const dynamic = "force-dynamic";

export default async function LogsPage({ searchParams }: { searchParams: Promise<Record<string, string>> }) {
  const q = await searchParams;
  const a = await getActiveOrg();
  if (!a) return null;
  if (!a.can("api_tokens.manage")) return <Notice tone="info">Owners and administrators can see request logs.</Notice>;
  const query = Object.fromEntries(Object.entries({ status: q.status, method: q.method, environment: q.environment, search: q.search, page: q.page }).filter(([, v]) => v));
  const r = await portal<ApiLog[]>(a.org.id, "developer/logs", { query });
  if (!r.ok) return <Unavailable detail={r.problem.detail} />;
  const tone = (s: number) => (s >= 500 ? "text-danger" : s >= 400 ? "text-warning" : "text-success");
  return (
    <>
      <PageHeader title="API request logs" description="One line per request made with a key or OAuth token. Only the route template, status, timing and caller address are kept: never request bodies, query strings, headers or tokens." />
      <DeveloperNav current="/logs" />
      <form action="/account/developer/logs" className="mb-4 flex flex-wrap items-end gap-3">
        <label className="type-body-sm flex flex-col gap-1">Route contains<input name="search" defaultValue={q.search ?? ""} className="h-10 w-56 rounded-md border border-line bg-surface px-3" /></label>
        <label className="type-body-sm flex flex-col gap-1">Status<select name="status" defaultValue={q.status ?? ""} className="h-10 rounded-md border border-line bg-surface px-3"><option value="">Any</option><option value="2xx">2xx</option><option value="4xx">4xx</option><option value="5xx">5xx</option><option value="429">429</option></select></label>
        <label className="type-body-sm flex flex-col gap-1">Method<select name="method" defaultValue={q.method ?? ""} className="h-10 rounded-md border border-line bg-surface px-3"><option value="">Any</option>{["GET", "POST", "PATCH", "DELETE"].map((m) => <option key={m}>{m}</option>)}</select></label>
        <label className="type-body-sm flex flex-col gap-1">Environment<select name="environment" defaultValue={q.environment ?? ""} className="h-10 rounded-md border border-line bg-surface px-3"><option value="">Any</option><option value="live">Live</option><option value="sandbox">Sandbox</option></select></label>
        <button className="type-label h-10 rounded-md bg-primary px-4 text-primary-ink">Filter</button>
      </form>
      <Table caption="Request log" head={["Time", "Request", "Status", "Time taken", "From", "Key"]} empty={r.data.length ? undefined : "No requests match."}>
        {r.data.map((l) => (
          <tr key={l.id}>
            <td className="whitespace-nowrap">{formatDateTime(l.time)}</td>
            <td className="type-mono-sm break-all"><span className="text-ink">{l.method}</span> {l.route}{l.environment === "sandbox" ? <span className="type-body-sm ml-2 font-sans text-ink-muted">sandbox</span> : null}</td>
            <td className={`tabular-nums ${tone(l.status)}`}>{l.status}{l.error_code ? <span className="type-body-sm block text-ink-muted">{l.error_code}</span> : null}</td>
            <td className="tabular-nums">{l.duration_ms} ms</td>
            <td className="type-mono-sm">{l.ip ?? "—"}<span className="type-body-sm block max-w-[14rem] truncate font-sans text-ink-muted">{l.user_agent}</span></td>
            <td className="type-body-sm">{l.kind === "oauth" ? "OAuth" : "API key"} {l.token_id ? `#${l.token_id}` : ""}</td>
          </tr>
        ))}
      </Table>
      <Pager base="/account/developer/logs" current={q} pagination={r.meta.pagination as Pagination | undefined} />
    </>
  );
}

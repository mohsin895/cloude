import type { Metadata } from "next";
import { PageHeader } from "@/components/auth/PageHeader";
import { Pager, Status, Table, Unavailable } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import type { LogRow, Pagination } from "@/lib/integrations/types";
import { IntegrationsNav } from "../IntegrationsNav";

export const metadata: Metadata = { title: "Integration logs" };
export const dynamic = "force-dynamic";

export default async function Logs({ searchParams }: { searchParams: Promise<Record<string, string>> }) {
  await requireStaff("integrations.view");
  const q = await searchParams;
  const qs = new URLSearchParams(Object.entries({ level: q.level, direction: q.direction, search: q.search, connection: q.connection, from: q.from, to: q.to, page: q.page }).filter(([, v]) => v) as [string, string][]).toString();
  const r = await backend<LogRow[]>(`/staff/integrations/logs${qs ? `?${qs}` : ""}`, { auth: "staff" });
  if (!r.ok) return <Unavailable detail={r.problem.detail} />;
  return (
    <>
      <PageHeader title="Integration logs" description="Every test, health check, inbound webhook and error. Secrets, tokens, card data and credentials are removed before anything is written here." />
      <IntegrationsNav current="/logs" />
      <form action="/admin/integrations/logs" className="mb-4 flex flex-wrap items-end gap-3">
        <label className="type-body-sm flex flex-col gap-1">Search<input name="search" defaultValue={q.search ?? ""} className="h-10 w-56 rounded-md border border-line bg-surface px-3" /></label>
        <label className="type-body-sm flex flex-col gap-1">Level<select name="level" defaultValue={q.level ?? ""} className="h-10 rounded-md border border-line bg-surface px-3"><option value="">Any</option>{["info", "warning", "error"].map((s) => <option key={s}>{s}</option>)}</select></label>
        <label className="type-body-sm flex flex-col gap-1">Direction<select name="direction" defaultValue={q.direction ?? ""} className="h-10 rounded-md border border-line bg-surface px-3"><option value="">Any</option>{["inbound", "outbound", "system"].map((s) => <option key={s}>{s}</option>)}</select></label>
        <label className="type-body-sm flex flex-col gap-1">From<input type="date" name="from" defaultValue={q.from ?? ""} className="h-10 rounded-md border border-line bg-surface px-3" /></label>
        <label className="type-body-sm flex flex-col gap-1">To<input type="date" name="to" defaultValue={q.to ?? ""} className="h-10 rounded-md border border-line bg-surface px-3" /></label>
        <button className="type-label h-10 rounded-md bg-primary px-4 text-primary-ink">Filter</button>
      </form>
      <Table caption="Integration logs" head={["Time", "Level", "Connection", "Event", "Result", "Message"]} empty={r.data.length ? undefined : "No log entries match."}>
        {r.data.map((l) => (
          <tr key={l.id}>
            <td className="whitespace-nowrap">{formatDateTime(l.created_at)}</td>
            <td><Status value={l.level} /></td>
            <td className="type-body-sm">{l.provider ? `${l.provider}: ${l.connection ?? ""}` : "Platform"}<span className="block text-ink-muted">{l.direction}</span></td>
            <td className="type-mono-sm">{l.event}</td>
            <td className="type-body-sm tabular-nums">{l.status_code ? `HTTP ${l.status_code}` : "—"}{l.duration_ms ? <span className="block text-ink-muted">{l.duration_ms} ms</span> : null}</td>
            <td className="type-body-sm max-w-md break-words">{l.message}</td>
          </tr>
        ))}
      </Table>
      <Pager base="/admin/integrations/logs" current={q} pagination={(r.meta as { pagination?: Pagination } | undefined)?.pagination} />
    </>
  );
}

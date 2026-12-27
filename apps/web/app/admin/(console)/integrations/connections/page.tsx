import type { Metadata } from "next";
import Link from "next/link";
import { PageHeader } from "@/components/auth/PageHeader";
import { Pager, Status, Table, Unavailable } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import type { Connection, Pagination } from "@/lib/integrations/types";
import { IntegrationsNav } from "../IntegrationsNav";

export const metadata: Metadata = { title: "Connections" };
export const dynamic = "force-dynamic";

export default async function Connections({ searchParams }: { searchParams: Promise<Record<string, string>> }) {
  await requireStaff("integrations.view");
  const q = await searchParams;
  const qs = new URLSearchParams(Object.entries({ status: q.status, environment: q.environment, search: q.search, category: q.category, page: q.page }).filter(([, v]) => v) as [string, string][]).toString();
  const r = await backend<Connection[]>(`/staff/integrations/connections${qs ? `?${qs}` : ""}`, { auth: "staff" });
  if (!r.ok) return <Unavailable detail={r.problem.detail} />;
  return (
    <>
      <PageHeader title="Connections" description="One row per set of credentials. Create new connections from a provider in the directory." />
      <IntegrationsNav current="/connections" />
      <form action="/admin/integrations/connections" className="mb-4 flex flex-wrap items-end gap-3">
        <label className="type-body-sm flex flex-col gap-1">Search<input name="search" defaultValue={q.search ?? ""} className="h-10 w-56 rounded-md border border-line bg-surface px-3" /></label>
        <label className="type-body-sm flex flex-col gap-1">Status<select name="status" defaultValue={q.status ?? ""} className="h-10 rounded-md border border-line bg-surface px-3"><option value="">Any</option>{["healthy", "degraded", "down", "untested"].map((s) => <option key={s}>{s}</option>)}</select></label>
        <label className="type-body-sm flex flex-col gap-1">Environment<select name="environment" defaultValue={q.environment ?? ""} className="h-10 rounded-md border border-line bg-surface px-3"><option value="">Any</option><option value="sandbox">Sandbox</option><option value="production">Production</option></select></label>
        <button className="type-label h-10 rounded-md bg-primary px-4 text-primary-ink">Filter</button>
      </form>
      <Table caption="Connections" head={["Provider", "Label", "Environment", "State", "Status", "Version", "Last tested", ""]} empty={r.data.length ? undefined : "No connections yet. Open a provider in the directory to add one."}>
        {r.data.map((c) => (
          <tr key={c.id}>
            <td>{c.provider.name}</td><td>{c.label}</td><td>{c.environment}</td>
            <td><Status value={c.enabled ? "active" : "disabled"} /></td>
            <td><Status value={c.status} />{c.consecutive_failures ? <span className="type-body-sm block text-ink-muted">{c.consecutive_failures} failed in a row</span> : null}</td>
            <td className="type-mono-sm">{c.api_version ?? "—"}{c.version_status && c.version_status !== "current" ? <span className="type-body-sm block font-sans text-warning">{c.version_status}</span> : null}</td>
            <td className="whitespace-nowrap">{c.last_tested_at ? formatDateTime(c.last_tested_at) : "Never"}</td>
            <td><Link className="type-label text-primary hover:underline" href={`/admin/integrations/connections/${c.id}`}>Open</Link></td>
          </tr>
        ))}
      </Table>
      <Pager base="/admin/integrations/connections" current={q} pagination={(r.meta as { pagination?: Pagination } | undefined)?.pagination} />
    </>
  );
}

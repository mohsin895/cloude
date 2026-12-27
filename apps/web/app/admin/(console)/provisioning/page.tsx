import type { Metadata } from "next";
import Link from "next/link";
import { PageHeader } from "@/components/auth/PageHeader";
import { Pager, SortHeader, Status, Table, Unavailable } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import type { Pagination } from "@/lib/mgmt/types";

export const metadata: Metadata = { title: "Provisioning queue" };
export const dynamic = "force-dynamic";
type Row = { id: string; action: string; status: string; attempts: number; error: string | null; created_at: string; service_id: string; service: string | null; service_status: string; organization: string; organization_id: string; order_id: string | null; order_number: string | null; plan: string | null; waiting_seconds: number };

function waited(s: number): string {
  if (s < 3600) return `${Math.max(1, Math.round(s / 60))} min`;
  if (s < 172800) return `${Math.round(s / 3600)} h`;
  return `${Math.round(s / 86400)} days`;
}

export default async function ProvisioningQueue({ searchParams }: { searchParams: Promise<Record<string, string>> }) {
  await requireStaff("services.view");
  const q = await searchParams;
  const mode = q.mode === "failed" ? "failed" : "manual";
  const query = new URLSearchParams(Object.entries({ mode, page: q.page, q: q.q, sort: q.sort }).filter((e): e is [string, string] => Boolean(e[1])));
  const r = await backend<Row[]>(`/staff/mgmt/provisioning-queue?${query}`, { auth: "staff" });
  if (!r.ok) return <Unavailable detail={r.problem.detail} />;
  const counts = (r.meta.counts ?? {}) as { manual?: number; failed?: number };
  const tab = (m: string, label: string, n?: number) => <Link key={m} href={m === "manual" ? "/admin/provisioning" : `/admin/provisioning?mode=${m}`} aria-current={mode === m ? "page" : undefined} className={`type-label inline-block border-b-2 px-3 py-2 ${mode === m ? "border-primary text-ink" : "border-transparent text-ink-muted hover:text-ink"}`}>{label} <span className="tabular-nums text-ink-subtle">({n ?? 0})</span></Link>;
  return (
    <>
      <PageHeader title="Provisioning queue" description="Services waiting for a person to set them up, and automated set-ups that failed. Open the order to complete, fail or retry an item: completion records what was really set up, so it is done there with that confirmation." />
      <nav aria-label="Queue" className="mb-5 flex gap-1 overflow-x-auto border-b border-line">{tab("manual", "Waiting for manual set-up", counts.manual)}{tab("failed", "Failed or given up", counts.failed)}</nav>
      <form className="mb-4 flex flex-wrap items-end gap-3" action="/admin/provisioning"><input type="hidden" name="mode" value={mode} />
        <label className="type-body-sm flex flex-col gap-1">Search<input name="q" defaultValue={q.q ?? ""} placeholder="Customer, service or order" className="h-10 w-64 rounded-md border border-line bg-surface px-3" /></label>
        <button className="type-label h-10 rounded-md bg-primary px-4 text-primary-ink">Filter</button></form>
      <Table caption="Provisioning queue" head={[<SortHeader key="o" label="Customer" field="organization" base="/admin/provisioning" current={{ ...q, mode }} />, "Service", "Plan", "Order", "Action", <SortHeader key="c" label="Waiting" field="created_at" base="/admin/provisioning" current={{ ...q, mode }} />, "State"]} empty={r.data.length ? undefined : mode === "manual" ? "Nothing is waiting for manual set-up." : "No failed provisioning jobs."}>
        {r.data.map((j) => (
          <tr key={j.id}><td><Link className="type-label text-primary hover:underline" href={`/admin/crm/${j.organization_id}`}>{j.organization}</Link></td><td>{j.service ?? "—"}<span className="block"><Status value={j.service_status} /></span></td><td>{j.plan ?? "—"}</td>
            <td>{j.order_id ? <Link className="text-primary hover:underline" href={`/admin/orders/${j.order_id}`}>{j.order_number}</Link> : "—"}</td><td>{j.action}</td>
            <td className="whitespace-nowrap">{waited(j.waiting_seconds)}<span className="type-body-sm block text-ink-muted">{formatDateTime(j.created_at)}</span></td>
            <td><Status value={j.status} />{j.attempts ? <span className="type-body-sm block text-ink-muted">{j.attempts} attempt(s)</span> : null}{j.error ? <span className="type-body-sm block max-w-xs text-danger">{j.error}</span> : null}</td></tr>
        ))}
      </Table>
      <Pager base="/admin/provisioning" current={{ ...q, mode }} pagination={r.meta.pagination as Pagination | undefined} />
    </>
  );
}

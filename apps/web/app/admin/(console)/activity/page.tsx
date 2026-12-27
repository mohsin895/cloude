import type { Metadata } from "next";
import Link from "next/link";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import type { ActivityEntry, Paginated } from "@/lib/auth/types";

export const metadata: Metadata = { title: "Activity log" };

function describe(e: ActivityEntry): string {
  if (e.event === "staff.request" && e.context) return `${e.context.method} ${e.context.route ?? e.context.path} → ${e.context.status}`;
  const changed = e.new_values ? Object.keys(e.new_values).filter((k) => !["id", "created_at", "updated_at"].includes(k)).slice(0, 6).join(", ") : "";
  return changed ? `changed ${changed}` : "";
}

export default async function ActivityPage({ searchParams }: { searchParams: Promise<{ page?: string; event?: string }> }) {
  await requireStaff("audit.view");
  const sp = await searchParams;
  const page = Math.max(1, Number(sp.page ?? 1) || 1);
  const qs = new URLSearchParams({ page: String(page), ...(sp.event ? { event: sp.event } : {}) });
  const r = await backend<ActivityEntry[]>(`/staff/activity?${qs}`, { auth: "staff" });
  const last = ((r.ok ? r.meta : {}) as Paginated).pagination?.last_page ?? 1;
  return (
    <>
      <PageHeader title="Activity log" description="Every change made by staff, from the append-only audit trail. Entries cannot be edited or deleted." />
      <Section title="Recent activity" action={
        <form className="flex gap-2"><label className="sr-only" htmlFor="event">Filter by event</label>
          <input id="event" name="event" defaultValue={sp.event} placeholder="e.g. staff_user.*" className="type-body-sm h-8 rounded-sm border border-line-strong bg-surface px-2" />
          <button className="type-label h-8 rounded-sm border border-line-strong px-3" type="submit">Filter</button></form>
      }>
        <div className="overflow-x-auto">
          <table className="w-full text-left">
            <thead><tr className="type-overline text-ink-subtle"><th className="py-2 pr-4">When</th><th className="py-2 pr-4">Staff</th><th className="py-2 pr-4">Event</th><th className="py-2">Details</th></tr></thead>
            <tbody className="divide-y divide-line" data-testid="activity">
              {(r.ok ? r.data : []).map((e) => (
                <tr key={e.id} className="type-body-sm align-top">
                  <td className="whitespace-nowrap py-3 pr-4 text-ink-muted">{formatDateTime(e.at)}</td>
                  <td className="py-3 pr-4 text-ink">{e.staff_name ?? "—"}</td>
                  <td className="py-3 pr-4 font-mono text-ink">{e.event}</td>
                  <td className="py-3 text-ink-muted">{describe(e)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
        {last > 1 ? (
          <nav className="mt-4 flex gap-4" aria-label="Pages">
            {page > 1 ? <Link className="type-label text-primary" href={`?${new URLSearchParams({ ...(sp.event ? { event: sp.event } : {}), page: String(page - 1) })}`}>← Newer</Link> : null}
            <span className="type-body-sm text-ink-muted">Page {page} of {last}</span>
            {page < last ? <Link className="type-label text-primary" href={`?${new URLSearchParams({ ...(sp.event ? { event: sp.event } : {}), page: String(page + 1) })}`}>Older →</Link> : null}
          </nav>
        ) : null}
      </Section>
    </>
  );
}

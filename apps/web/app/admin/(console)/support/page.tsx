import type { Metadata } from "next";
import Link from "next/link";
import { PageHeader } from "@/components/auth/PageHeader";
import { SupportNav } from "@/components/admin/SupportNav";
import { Pager, Status, Table, Toolbar } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import type { Pagination } from "@/lib/portal/types";
import type { SlaState, StaffTicketRow, SupportStats } from "@/lib/support/staff";

export const metadata: Metadata = { title: "Support tickets" };
export const dynamic = "force-dynamic";

const SLA_TEXT: Record<string, string> = { met: "Met", ok: "On track", at_risk: "At risk", breached: "Breached", paused: "Paused", closed: "—" };
const SLA_CLASS: Record<string, string> = { breached: "text-danger font-semibold", at_risk: "text-warning font-semibold" };
function Sla({ label, state, due }: { label: string; state: SlaState; due: string | null }) {
  return <span className={`type-body-sm block ${SLA_CLASS[state ?? ""] ?? "text-ink-muted"}`}>{label}: {SLA_TEXT[state ?? "closed"]}{due && state !== "met" && state !== "closed" ? ` · ${formatDateTime(due)}` : ""}</span>;
}

export default async function Tickets({ searchParams }: { searchParams: Promise<Record<string, string>> }) {
  const me = await requireStaff("support.view");
  const q = await searchParams;
  const query = new URLSearchParams(Object.entries({ page: q.page, status: q.status, priority: q.priority, assigned: q.assigned, sla: q.sla, escalated: q.escalated, spam: q.spam, search: q.search, sort: q.sort }).filter((e): e is [string, string] => Boolean(e[1])));
  const [list, stats] = await Promise.all([backend<StaffTicketRow[]>(`/staff/support/tickets?${query}`, { auth: "staff" }), backend<SupportStats>("/staff/support/stats?days=30", { auth: "staff" })]);
  const canManage = me.permissions.includes("support.manage");
  const sum = (list.ok ? list.meta.summary : null) as Record<string, number> | null;
  const tile = (label: string, value: number | string | null | undefined, href?: string) => (
    <div className="rounded-xl border border-line bg-surface p-4"><p className="type-body-sm text-ink-muted">{label}</p><p className="type-heading-md text-ink">{value ?? "—"}</p>{href ? <Link href={href} className="type-body-sm text-primary hover:underline">View</Link> : null}</div>
  );
  return (
    <>
      <PageHeader title="Support tickets" description="Work the queue by SLA. Times are measured around the clock; a ticket waiting on the customer pauses its clock." />
      <SupportNav active={q.spam ? "/admin/support?spam=1" : "/admin/support"} canManage={canManage} />
      {sum ? (
        <div className="mb-6 grid grid-cols-2 gap-3 md:grid-cols-6">
          {tile("Open", sum.open, "/admin/support?status=active")}{tile("Unassigned", sum.unassigned, "/admin/support?status=active&assigned=none")}{tile("Mine", sum.mine, "/admin/support?status=active&assigned=me")}
          {tile("SLA breached", sum.breached, "/admin/support?sla=breached")}{tile("Escalated", sum.escalated, "/admin/support?escalated=1")}{tile("Held as spam", sum.spam_held, "/admin/support?spam=1")}
        </div>
      ) : null}
      {stats.ok ? (
        <p className="type-body-sm mb-4 text-ink-muted" data-testid="support-stats">Last {stats.data.days} days: {stats.data.tickets} tickets · {stats.data.resolved} resolved · first reply within SLA {stats.data.first_response_within_sla_pct ?? "—"}% · satisfaction {stats.data.csat.average ?? "—"}/5 from {stats.data.csat.responses} survey{stats.data.csat.responses === 1 ? "" : "s"}.</p>
      ) : null}
      <Toolbar base="/admin/support" current={q} search="Search subject, number, customer or email" hidden={q.spam ? { spam: q.spam } : {}} filters={[
        { name: "status", label: "Status", options: [["active", "All open"], ["open", "Open"], ["awaiting_staff", "Awaiting staff"], ["awaiting_customer", "Awaiting customer"], ["on_hold", "On hold"], ["resolved", "Resolved"], ["closed", "Closed"]].map(([value, label]) => ({ value, label })) },
        { name: "priority", label: "Priority", options: ["urgent", "high", "normal", "low"].map((v) => ({ value: v, label: v })) },
        { name: "assigned", label: "Assignee", options: [{ value: "me", label: "Me" }, { value: "none", label: "Unassigned" }] },
        { name: "sla", label: "SLA", options: [{ value: "breached", label: "Breached" }, { value: "at_risk", label: "At risk" }] },
        { name: "sort", label: "Sort", options: [{ value: "due", label: "Reply due" }, { value: "priority", label: "Priority" }, { value: "updated", label: "Last update" }, { value: "created", label: "Newest" }] },
      ]} />
      {!list.ok ? <p className="text-danger">{list.problem.detail}</p> : (
        <>
          <Table caption="Tickets" head={["Ticket", "Customer", "Status", "Priority", "SLA", "Assignee"]} empty={list.data.length ? undefined : "No tickets match."}>
            {list.data.map((t) => (
              <tr key={t.id} data-testid="ticket-row">
                <td><Link href={`/admin/support/${t.id}`} className="text-primary hover:underline">{t.number}</Link><span className="block">{t.subject}</span><span className="type-body-sm block text-ink-muted">{t.department}{t.category ? ` · ${t.category}` : ""} · {t.channel}</span></td>
                <td>{t.customer ?? "—"}<span className="type-body-sm block text-ink-muted">{t.customer_email}</span></td>
                <td><Status value={t.status} />{t.escalation_level ? <span className="type-body-sm block text-warning">Escalated L{t.escalation_level}</span> : null}</td>
                <td><Status value={t.priority} dot={false} /></td>
                <td><Sla label="Reply" state={t.sla.first_response} due={t.sla.first_response_due_at} /><Sla label="Fix" state={t.sla.resolution} due={t.sla.resolution_due_at} /></td>
                <td>{t.assignee ?? <span className="text-ink-muted">Unassigned</span>}</td>
              </tr>
            ))}
          </Table>
          <Pager base="/admin/support" current={q} pagination={list.meta.pagination as Pagination | undefined} />
        </>
      )}
    </>
  );
}

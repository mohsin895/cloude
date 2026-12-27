import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { ActionButton } from "@/components/admin/EntityForm";
import { Back, Denied, KeyValues, Status, Unavailable } from "@/components/portal/Bits";
import { backend } from "@/lib/auth/backend";
import { formatDateTime } from "@/lib/auth/format";
import { requireStaff } from "@/lib/auth/session";
import type { StaffTicketDetail, SupportConfig } from "@/lib/support/staff";
import { StaffReplyForm, TicketControls } from "./TicketPanels";

export const metadata: Metadata = { title: "Ticket" };
export const dynamic = "force-dynamic";

const kb = (b: number) => (b > 1048576 ? `${(b / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(b / 1024))} KB`);
const SCAN: Record<string, string> = { clean: "Checked", pending: "Not yet checked", infected: "Blocked: malware", blocked: "Blocked" };

export default async function StaffTicket({ params }: { params: Promise<{ id: string }> }) {
  const me = await requireStaff("support.view");
  const { id } = await params;
  if (!/^[0-9a-z]{26}$/.test(id)) notFound();
  const canReply = me.permissions.includes("support.reply");
  const res = await backend<StaffTicketDetail>(`/staff/support/tickets/${id}`, { auth: "staff" });
  if (!res.ok) { if (res.status === 404) notFound(); if (res.status === 403) return <Denied what="this ticket" />; return <Unavailable detail={res.problem.detail} />; }
  const t = res.data;
  // Departments, categories and staff come from the manager-only config call; agents without it can still reply and change status.
  const cfg = me.permissions.includes("support.manage") ? await backend<SupportConfig>("/staff/support/config", { auth: "staff" }) : null;
  const deptId = cfg?.ok ? cfg.data.departments.find((d) => d.name === t.department)?.id ?? "" : "";
  const catId = cfg?.ok ? cfg.data.categories.find((c) => c.name === t.category && c.department_id === deptId)?.id ?? null : null;
  return (
    <>
      <Back href="/admin/support" label="Tickets" />
      <PageHeader title={`${t.number} · ${t.subject}`} description={<span className="inline-flex flex-wrap items-center gap-2"><Status value={t.status} /><Status value={t.priority} dot={false} />{t.escalation_level ? <span className="text-warning">Escalated level {t.escalation_level}</span> : null}{t.is_spam ? <span className="text-danger">Held as spam (score {t.spam_score})</span> : null}</span>} />
      <div className="grid gap-x-6 lg:grid-cols-[2fr_1fr]">
        <div>
          <ol className="mb-8 flex flex-col gap-4" aria-label="Conversation">
            {t.messages.map((m) => (
              <li key={m.id} data-testid={m.internal ? "internal-note" : "ticket-message"} className={`rounded-xl border p-5 ${m.internal ? "border-warning/50 bg-warning-soft/40" : m.from_staff ? "border-primary/30 bg-primary-soft/40" : "border-line bg-surface"}`}>
                <p className="type-label text-ink">{m.author}{m.internal ? <span className="type-body-sm ml-2 rounded-full bg-warning-soft px-2 py-0.5 font-normal">Internal note</span> : null}<span className="type-body-sm ml-2 font-normal text-ink-muted">{formatDateTime(m.at)}</span></p>
                <div className="type-body-md mt-2 whitespace-pre-wrap break-words text-ink">{m.body}</div>
                {m.files.length ? (
                  <ul className="mt-3 flex flex-col gap-1" aria-label="Attachments">{m.files.map((f) => (
                    <li key={f.id} className="type-body-sm text-ink-muted">{f.scan === "clean" ? <a className="text-primary hover:underline" href={`/admin/support/file?ticket=${t.id}&file=${f.id}`} download>{f.name}</a> : <span>{f.name}</span>} · {kb(f.size)} · {SCAN[f.scan] ?? f.scan}{f.scanner ? ` (${f.scanner})` : ""}</li>
                  ))}</ul>
                ) : null}
              </li>
            ))}
          </ol>
          {canReply ? <Section title="Reply"><StaffReplyForm ticketId={t.id} canned={t.canned} /></Section> : <p className="type-body-md text-ink-muted">Your role can read tickets but not reply.</p>}
        </div>
        <div>
          <Section title="Details">
            <KeyValues items={[
              ["Customer", t.customer ?? "—"], ["Contact", `${t.requester.name ?? ""} ${t.requester.email ?? ""}`.trim() || "—"], ["Account", t.requester.verified_account ? "Signed-in customer" : "Visitor (email not verified)"],
              ["Department", t.department ?? "—"], ["Category", t.category ?? "—"], ["Channel", t.channel], ["Assignee", t.assignee ?? "Unassigned"], ["Opened", formatDateTime(t.created_at)],
              ["First reply due", t.sla.first_response_due_at ? `${formatDateTime(t.sla.first_response_due_at)} (${t.sla.first_response})` : "—"],
              ["Resolution due", t.sla.resolution_due_at ? `${formatDateTime(t.sla.resolution_due_at)} (${t.sla.resolution})` : "—"],
              ...(t.sla.paused ? [["SLA clock", "Paused while waiting"] as [string, string]] : []),
              ...(t.chat_conversation_id ? [["From chat", <Link key="c" href={`/admin/chat?open=${t.chat_conversation_id}`} className="text-primary hover:underline">Open conversation</Link>] as [string, React.ReactNode]] : []),
            ]} />
          </Section>
          {canReply ? (
            <Section title="Manage">
              <TicketControls ticket={{ id: t.id, status: t.status, priority: t.priority, assigned_to: t.assigned_to, department_id: deptId, category_id: catId, escalation_level: t.escalation_level, is_spam: t.is_spam }}
                full={Boolean(cfg?.ok)} staff={cfg?.ok ? cfg.data.staff : []} departments={cfg?.ok ? cfg.data.departments : []} categories={cfg?.ok ? cfg.data.categories : []} />
              <div className="mt-4"><ActionButton area="support" path={`tickets/${t.id}/spam`} body={{ spam: !t.is_spam }} label={t.is_spam ? "Not spam: release to queue" : "Hold as spam"} confirm={t.is_spam ? undefined : "Hold this ticket out of the queue as spam? The customer is not notified."} variant="secondary" /></div>
            </Section>
          ) : null}
          {t.survey ? <Section title="Satisfaction">{t.survey.rating ? <p className="type-body-md text-ink">{t.survey.rating}/5{t.survey.comment ? `: ${t.survey.comment}` : ""}</p> : <p className="type-body-md text-ink-muted">Survey sent, no answer yet.</p>}</Section> : null}
          <Section title="History">
            <ol className="flex flex-col gap-2" aria-label="History">{t.history.map((h, i) => (
              <li key={i} className="type-body-sm text-ink-muted"><span className="text-ink">{h.event.replaceAll("_", " ")}</span>{h.data?.to ? ` → ${String(h.data.to).replaceAll("_", " ")}` : ""}{h.data?.reason ? ` (${String(h.data.reason)})` : ""} · {h.actor}<span className="block text-ink-subtle">{formatDateTime(h.at)}{h.customer_visible ? "" : " · staff only"}</span></li>
            ))}</ol>
          </Section>
        </div>
      </div>
    </>
  );
}

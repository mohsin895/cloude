import type { Metadata } from "next";
import Link from "next/link";
import { notFound } from "next/navigation";
import { Avatar } from "@nelsis/ui";
import { Notice } from "@/components/auth/Notice";
import { PageHeader, Section } from "@/components/auth/PageHeader";
import { Back, Denied, KeyValues, Status, Unavailable } from "@/components/portal/Bits";
import { formatDateTime } from "@/lib/auth/format";
import { getActiveOrg, portal } from "@/lib/portal/org";
import type { TicketDetail } from "@/lib/portal/types";
import { closeTicketAction } from "../../portal-actions";
import { ReplyForm, SurveyForm } from "./TicketForms";

const EVENT_LABEL: Record<string, string> = { created: "Ticket opened", status_changed: "Status changed", reopened: "Reopened", replied: "Reply sent", closed: "Closed", resolved: "Marked resolved", escalated: "Escalated", reassigned: "Assigned to an agent", priority_changed: "Priority changed", survey_submitted: "Feedback received" };
const size = (b: number) => (b > 1048576 ? `${(b / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(b / 1024))} KB`);

export const metadata: Metadata = { title: "Ticket" };

export default async function TicketPage({ params, searchParams }: { params: Promise<{ id: string }>; searchParams: Promise<{ created?: string }> }) {
  const { id } = await params;
  const active = await getActiveOrg();
  if (!active) notFound();
  if (!active.can("support.view")) return <Denied what="support tickets" />;
  const res = await portal<TicketDetail>(active.org.id, `support/tickets/${id}`);
  if (!res.ok) { if (res.status === 404) notFound(); return <Unavailable detail={res.problem.detail} />; }
  const t = res.data;
  return (
    <>
      <Back href="/account/support" label="Support" />
      <PageHeader title={t.subject} description={<span className="inline-flex flex-wrap items-center gap-2"><Status value={t.status} /><span>{t.number} · {t.department}</span></span>} />
      {(await searchParams).created ? <Notice tone="success" className="mb-6">Ticket opened. We’ll reply here and email everyone following it.</Notice> : null}
      <div className="grid gap-x-6 lg:grid-cols-[2fr_1fr]">
        <div>
          <ol className="mb-8 flex flex-col gap-4" aria-label="Conversation">
            {t.messages.map((m) => (
              <li key={m.id} className={`rounded-xl border p-5 ${m.from_staff ? "border-primary/30 bg-primary-soft/40" : "border-line bg-surface"}`}>
                <div className="mb-3 flex items-center gap-3"><Avatar name={m.author} size="sm" /><div><p className="type-label text-ink">{m.author}</p><p className="type-body-sm text-ink-muted">{formatDateTime(m.at)}</p></div></div>
                <div className="type-body-md whitespace-pre-wrap break-words text-ink">{m.body}</div>
                {m.files.length ? (
                  <ul className="mt-3 flex flex-wrap gap-2" aria-label="Attachments">
                    {m.files.map((f) => (
                      <li key={f.id} className="type-body-sm rounded-md border border-line bg-surface px-3 py-1.5">
                        {f.available ? <a href={`/account/support/file?ticket=${t.id}&file=${f.id}`} className="text-primary hover:underline" download>{f.name}</a> : <span className="text-ink-muted" title="Still being checked, or blocked by the file check">{f.name} · not available</span>} <span className="text-ink-subtle">{size(f.size)}</span>
                      </li>
                    ))}
                  </ul>
                ) : null}
              </li>
            ))}
          </ol>
          {t.can_reply ? <Section title="Reply"><ReplyForm ticketId={t.id} /></Section> : t.status === "closed" ? <p className="type-body-md text-ink-muted">This ticket is closed. <Link href="/account/support/new" className="text-primary hover:underline">Open a new ticket</Link> and mention {t.number} if you need more help.</p> : null}
        </div>
        <div>
          <Section title="Details">
            <KeyValues items={[["Priority", <Status key="p" value={t.priority} dot={false} />], ["Category", t.category ?? "—"], ["Opened", formatDateTime(t.created_at)], ["Last activity", formatDateTime(t.last_activity_at)],
              ...(t.first_response_due_at && !t.messages.some((m) => m.from_staff) ? [["First reply target", formatDateTime(t.first_response_due_at)] as [string, string]] : []),
              ["Service", t.service ? <Link key="s" href={`/account/service/${t.service.id}`} className="text-primary hover:underline">{t.service.name}</Link> : "None"]]} />
          </Section>
          {t.survey?.open ? <Section title="Rate our support"><SurveyForm ticketId={t.id} /></Section> : t.survey?.rating ? <Section title="Your feedback"><p className="type-body-md text-ink">You rated this {t.survey.rating} out of 5. Thank you.</p></Section> : null}
          <Section title="History">
            <ol className="flex flex-col gap-2" aria-label="Ticket history">
              {t.history.map((h, i) => (
                <li key={i} className="type-body-sm text-ink-muted"><span className="text-ink">{EVENT_LABEL[h.event] ?? h.event.replaceAll("_", " ")}</span>{h.data?.to ? <> → {String(h.data.to).replaceAll("_", " ")}</> : null}<span className="block text-ink-subtle">{h.at ? formatDateTime(h.at) : ""}</span></li>
              ))}
            </ol>
          </Section>
          {t.can_reply ? (
            <Section title="Solved?">
              <form action={closeTicketAction}><input type="hidden" name="ticket" value={t.id} /><button type="submit" className="type-label h-9 rounded-md border border-line px-3 text-ink hover:bg-surface-sunken">Close ticket</button></form>
            </Section>
          ) : null}
        </div>
      </div>
    </>
  );
}
